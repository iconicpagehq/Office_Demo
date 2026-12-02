<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Services\InvoiceEmailService;
use App\Services\InvoiceNumberGenerator;
use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InvoiceController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request)
    {
        $query = Invoice::with(['customer', 'creator'])
            ->withSum('payments as paid_amount', 'amount')
            ->applyDataScope($request->user(), 'invoices');

        if ($request->filled('status')) {
            $status = $request->query('status');
            $status === 'overdue' ? $query->overdue() : $query->where('status', $status);
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->integer('customer_id'));
        }

        if ($request->filled('search')) {
            $query->where('invoice_number', 'like', '%' . $request->query('search') . '%');
        }

        if ($request->filled('date_from')) {
            $query->whereDate('invoice_date', '>=', $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('invoice_date', '<=', $request->query('date_to'));
        }

        $invoices = $query->latest('invoice_date')->latest('id')->paginate($this->perPage($request));

        $rows = $invoices->getCollection();
        $summary = [
            'count' => $invoices->total(),
            'invoiced' => (float) $rows->sum('total_amount'),
            'paid' => (float) $rows->sum(fn (Invoice $invoice) => (float) ($invoice->paid_amount ?? 0)),
            'outstanding' => (float) $rows->reject(fn (Invoice $invoice) => $invoice->status === 'cancelled')
                ->sum(fn (Invoice $invoice) => max(0, (float) $invoice->total_amount - (float) ($invoice->paid_amount ?? 0))),
        ];

        return $this->sendResponse([
            'items' => $rows->map(fn (Invoice $invoice) => $this->invoicePayload($invoice))->values()->all(),
            'summary' => $summary,
            'pagination' => [
                'current_page' => $invoices->currentPage(),
                'per_page' => $invoices->perPage(),
                'total' => $invoices->total(),
                'last_page' => $invoices->lastPage(),
                'has_more' => $invoices->hasMorePages(),
            ],
        ], 'Invoices loaded.');
    }

    public function show(Request $request, Invoice $invoice)
    {
        $this->ensureVisible($request, $invoice);

        $invoice->load(['customer', 'creator', 'items.service', 'payments.creator']);
        $invoice->paid_amount = $invoice->getPaidAmount();

        return $this->sendResponse($this->invoicePayload($invoice, true), 'Invoice loaded.');
    }

    public function store(Request $request)
    {
        $validated = $this->validateInvoice($request, false);

        try {
            $invoice = DB::transaction(function () use ($request, $validated) {
                [$subtotal, $tax, $discount, $total] = $this->calculateTotals($validated);

                $invoice = Invoice::create([
                    'invoice_number' => InvoiceNumberGenerator::generate(),
                    'customer_id' => $validated['customer_id'],
                    'brand' => $validated['brand'] ?? null,
                    'invoice_date' => $validated['invoice_date'],
                    'due_date' => $validated['due_date'],
                    'subtotal' => $subtotal,
                    'tax_amount' => $tax,
                    'discount_amount' => $discount,
                    'total_amount' => $total,
                    'status' => $validated['status'] ?? 'draft',
                    'payment_terms' => $validated['payment_terms'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => $request->user()->id,
                ]);

                $this->replaceItems($invoice, $validated['items']);

                return $invoice;
            });
        } catch (\Throwable $e) {
            return $this->sendError('Could not create the invoice: ' . $e->getMessage(), [], 500);
        }

        $invoice->load(['customer', 'items.service', 'payments']);
        $invoice->paid_amount = 0;

        return $this->sendResponse($this->invoicePayload($invoice, true), 'Invoice created.', 201);
    }

    public function update(Request $request, Invoice $invoice)
    {
        $this->ensureVisible($request, $invoice);

        if (! in_array($invoice->status, ['draft', 'sent'], true) || $invoice->payments()->exists()) {
            return $this->sendError('Only draft or unpaid sent invoices can be edited.', [], 409);
        }

        $validated = $this->validateInvoice($request, true);

        try {
            DB::transaction(function () use ($invoice, $validated) {
                [$subtotal, $tax, $discount, $total] = $this->calculateTotals($validated);

                $invoice->fill([
                    'customer_id' => $validated['customer_id'],
                    'brand' => $validated['brand'] ?? null,
                    'invoice_date' => $validated['invoice_date'],
                    'due_date' => $validated['due_date'],
                    'subtotal' => $subtotal,
                    'tax_amount' => $tax,
                    'discount_amount' => $discount,
                    'total_amount' => $total,
                    'status' => $validated['status'] ?? $invoice->status,
                    'payment_terms' => $validated['payment_terms'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                ]);
                $invoice->save();

                $invoice->items()->delete();
                $this->replaceItems($invoice, $validated['items']);
            });
        } catch (\Throwable $e) {
            return $this->sendError('Could not update the invoice: ' . $e->getMessage(), [], 500);
        }

        $invoice = $invoice->fresh()->load(['customer', 'items.service', 'payments']);
        $invoice->paid_amount = $invoice->getPaidAmount();

        return $this->sendResponse($this->invoicePayload($invoice, true), 'Invoice updated.');
    }

    public function destroy(Request $request, Invoice $invoice)
    {
        $this->ensureVisible($request, $invoice);

        if ($invoice->payments()->exists() || $invoice->status === 'paid') {
            return $this->sendError('Invoices with payments cannot be deleted.', [], 409);
        }

        $invoice->delete();

        return $this->sendResponse([], 'Invoice deleted.');
    }

    public function send(Request $request, Invoice $invoice)
    {
        $this->ensureVisible($request, $invoice);

        if (in_array($invoice->status, ['paid', 'cancelled'], true)) {
            return $this->sendError('Cannot send an invoice with status ' . $invoice->status . '.', [], 409);
        }

        $sendEmail = $request->boolean('send_email', true);

        if ($invoice->status === 'draft') {
            $invoice->update(['status' => 'sent']);
        }

        if (! $sendEmail) {
            return $this->sendResponse(['email_sent' => false, 'invoice' => $this->invoicePayload($invoice)], 'Invoice marked as sent.');
        }

        try {
            $log = app(InvoiceEmailService::class)->queueInvoice($invoice, true, $request->user()->id);
        } catch (\Throwable $e) {
            return $this->sendError('The email could not be queued: ' . $e->getMessage(), [], 500);
        }

        if ($log === null) {
            return $this->sendError('Invoice marked as sent, but the customer has no email address.', [], 422);
        }

        return $this->sendResponse([
            'email_sent' => true,
            'recipient' => $log->recipient_email,
            'invoice' => $this->invoicePayload($invoice->fresh()),
        ], 'Invoice marked as sent and the email was queued.');
    }

    public function cancel(Request $request, Invoice $invoice)
    {
        $this->ensureVisible($request, $invoice);

        if ($invoice->status === 'paid') {
            return $this->sendError('A paid invoice cannot be cancelled.', [], 409);
        }

        $invoice->update(['status' => 'cancelled']);

        return $this->sendResponse($this->invoicePayload($invoice->fresh()), 'Invoice cancelled.');
    }

    public function addPayment(Request $request, Invoice $invoice)
    {
        $this->ensureVisible($request, $invoice);

        if (in_array($invoice->status, ['cancelled', 'paid'], true)) {
            return $this->sendError('Payments cannot be added to a ' . $invoice->status . ' invoice.', [], 409);
        }

        $remaining = $invoice->getRemainingAmount();

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:' . $remaining,
            'payment_date' => 'required|date|before_or_equal:today',
            'payment_method' => 'required|string|max:255',
            'reference_number' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        DB::transaction(function () use ($request, $invoice, $validated) {
            InvoicePayment::create([
                ...$validated,
                'invoice_id' => $invoice->id,
                'created_by' => $request->user()->id,
            ]);

            $invoice->refresh();
            $invoice->updateStatus();
        });

        $invoice = $invoice->fresh()->load('payments');
        $invoice->paid_amount = $invoice->getPaidAmount();

        return $this->sendResponse($this->invoicePayload($invoice, true), 'Payment recorded.', 201);
    }

    public function pdf(Request $request, Invoice $invoice)
    {
        $this->ensureVisible($request, $invoice);

        $fontsDir = storage_path('fonts');
        if (! is_dir($fontsDir)) {
            mkdir($fontsDir, 0755, true);
        }

        $invoice->load(['customer', 'items.service', 'payments.creator']);

        $pdf = PdfFacade::setOptions([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'isFontSubsettingEnabled' => true,
        ])->loadView('invoices.pdf', compact('invoice'));

        $filename = $invoice->getPdfFilename();
        $output = $pdf->output();

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename),
            'Content-Length' => strlen($output),
            'Cache-Control' => 'no-cache, private',
        ]);
    }

    private function validateInvoice(Request $request, bool $partial): array
    {
        $validated = $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'brand' => 'nullable|string|max:255',
            'invoice_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:invoice_date',
            'items' => 'required|array|min:1|max:1000',
            'items.*.service_id' => 'nullable|exists:services,id',
            'items.*.description' => 'nullable|string|max:1000',
            'items.*.quantity' => 'required|numeric|min:0.1|max:999999',
            'items.*.unit_price' => 'required|numeric|min:0.01|max:999999999',
            'tax_amount' => 'nullable|numeric|min:0|max:999999999',
            'discount_amount' => 'nullable|numeric|min:0|max:999999999',
            'status' => 'nullable|in:draft,sent,partial,paid,overdue,cancelled',
            'payment_terms' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:5000',
        ]);

        foreach ($validated['items'] as $index => $item) {
            if (empty($item['service_id']) && empty($item['description'])) {
                abort(response()->json([
                    'success' => false,
                    'message' => 'Each item needs a service or a description.',
                    'errors' => ["items.{$index}.description" => ['Each item needs a service or a description.']],
                ], 422));
            }
        }

        return $validated;
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function calculateTotals(array $validated): array
    {
        $subtotal = 0.0;
        foreach ($validated['items'] as $item) {
            $subtotal += (float) $item['quantity'] * (float) $item['unit_price'];
        }

        $tax = (float) ($validated['tax_amount'] ?? 0);
        $discount = (float) ($validated['discount_amount'] ?? 0);

        if ($discount > $subtotal) {
            abort(response()->json([
                'success' => false,
                'message' => 'The discount cannot exceed the subtotal.',
                'errors' => ['discount_amount' => ['The discount cannot exceed the subtotal.']],
            ], 422));
        }

        return [$subtotal, $tax, $discount, max(0, $subtotal + $tax - $discount)];
    }

    private function replaceItems(Invoice $invoice, array $items): void
    {
        foreach (array_values($items) as $index => $item) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'service_id' => $item['service_id'] ?? null,
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'total' => (float) $item['quantity'] * (float) $item['unit_price'],
                'item_order' => $index + 1,
            ]);
        }
    }

    private function ensureVisible(Request $request, Invoice $invoice): void
    {
        $visible = Invoice::query()
            ->applyDataScope($request->user(), 'invoices')
            ->whereKey($invoice->getKey())
            ->exists();

        abort_unless($visible, 404);
    }
}