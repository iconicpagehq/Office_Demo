<?php

namespace App\Http\Controllers\AppApi\Client;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\ClientPortalQueryService;
use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InvoiceController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request, ClientPortalQueryService $portal)
    {
        $validated = $request->validate([
            'customer' => 'nullable',
            'search' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(['sent', 'partial', 'paid', 'overdue', 'cancelled'])],
            'sort' => 'nullable|in:newest,oldest',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $user = $request->user();
        $customerId = $portal->resolveCustomerId($user, $validated['customer'] ?? null);

        $query = $portal->invoices($user, $customerId, $validated);
        $invoices = $query->paginate($this->perPage($request));

        $allRows = (clone $query)->reorder()
            ->select(['invoices.id', 'invoices.total_amount', 'invoices.status'])
            ->get();

        $paidByInvoice = InvoicePayment::query()
            ->whereIn('invoice_id', $allRows->pluck('id'))
            ->selectRaw('invoice_id, SUM(amount) as paid_total')
            ->groupBy('invoice_id')
            ->pluck('paid_total', 'invoice_id');

        $summary = [
            'count' => $invoices->total(),
            'invoiced' => (float) $allRows->sum('total_amount'),
            'paid' => (float) $paidByInvoice->sum(),
            'outstanding' => (float) $allRows
                ->reject(fn ($invoice) => $invoice->status === 'cancelled')
                ->sum(fn ($invoice) => max(0, (float) $invoice->total_amount - (float) ($paidByInvoice[$invoice->id] ?? 0))),
        ];

        return $this->sendResponse([
            'items' => $invoices->getCollection()->map(fn (Invoice $invoice) => $this->invoicePayload($invoice))->values()->all(),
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

    public function show(Request $request, int $invoice, ClientPortalQueryService $portal)
    {
        $record = $portal->findInvoice($request->user(), $invoice)->load([
            'customer:id,name,email,phone,company,address',
            'items.service:id,name',
            'payments' => fn ($query) => $query->orderByDesc('payment_date')->orderByDesc('id'),
        ]);

        return $this->sendResponse($this->invoicePayload($record, true), 'Invoice loaded.');
    }

    public function pdf(Request $request, int $invoice, ClientPortalQueryService $portal)
    {
        $record = $portal->findInvoice($request->user(), $invoice)->load([
            'customer',
            'items.service',
            'payments' => fn ($query) => $query->orderByDesc('payment_date')->orderByDesc('id'),
        ]);

        $fontsDir = storage_path('fonts');
        if (! is_dir($fontsDir)) {
            mkdir($fontsDir, 0755, true);
        }

        $pdf = PdfFacade::setOptions([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'isFontSubsettingEnabled' => true,
        ])->loadView('invoices.pdf', ['invoice' => $record]);

        $filename = $record->getPdfFilename();
        $output = $pdf->output();

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename),
            'Content-Length' => strlen($output),
            'Cache-Control' => 'no-cache, private',
        ]);
    }
}