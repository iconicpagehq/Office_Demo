<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Models\InvoicePayment;
use App\Services\ClientPortalQueryService;
use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    public function index(Request $request, ClientPortalQueryService $portal): View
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
        $customers = $portal->eligibleCustomers($user);
        $customerId = $portal->resolveCustomerId($user, $validated['customer'] ?? null);

        $invoicesQuery = $portal->invoices($user, $customerId, $validated);

        $invoices = (clone $invoicesQuery)->paginate(12)->withQueryString();

        $invoiceRows = (clone $invoicesQuery)
            ->select(['invoices.id', 'invoices.total_amount', 'invoices.status'])
            ->get();

        $paidByInvoice = InvoicePayment::query()
            ->whereIn('invoice_id', $invoiceRows->pluck('id'))
            ->selectRaw('invoice_id, SUM(amount) as paid_total')
            ->groupBy('invoice_id')
            ->pluck('paid_total', 'invoice_id');

        $invoicedTotal = (float) $invoiceRows->sum('total_amount');
        $paidTotal = (float) $paidByInvoice->sum();
        $outstandingTotal = (float) $invoiceRows
            ->reject(fn ($invoice) => $invoice->status === 'cancelled')
            ->sum(fn ($invoice) => max(0, (float) $invoice->total_amount - (float) ($paidByInvoice[$invoice->id] ?? 0)));

        return view('client_portal.invoices.index', [
            'customers' => $customers,
            'customerId' => $customerId,
            'invoices' => $invoices,
            'filters' => $validated,
            'summary' => [
                'count' => $invoices->total(),
                'invoiced' => $invoicedTotal,
                'paid' => $paidTotal,
                'outstanding' => $outstandingTotal,
            ],
            'statuses' => [
                'sent' => 'Sent',
                'partial' => 'Partially paid',
                'paid' => 'Paid',
                'overdue' => 'Overdue',
                'cancelled' => 'Cancelled',
            ],
        ]);
    }

    public function show(Request $request, int $invoice, ClientPortalQueryService $portal): View
    {
        $invoice = $portal->findInvoice($request->user(), $invoice)->load([
            'customer:id,name,email,phone,company,address',
            'items.service:id,name',
            'payments' => fn ($query) => $query->orderByDesc('payment_date')->orderByDesc('id'),
        ]);

        return view('client_portal.invoices.show', [
            'invoice' => $invoice,
        ]);
    }

    public function pdf(Request $request, int $invoice, ClientPortalQueryService $portal)
    {
        $invoice = $portal->findInvoice($request->user(), $invoice)->load([
            'customer',
            'items.service',
            'payments' => fn ($query) => $query->orderByDesc('payment_date')->orderByDesc('id'),
        ]);

        $fontsDir = storage_path('fonts');
        if (! is_dir($fontsDir)) {
            mkdir($fontsDir, 0755, true);
        }

        $options = [
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'isFontSubsettingEnabled' => true,
        ];

        $pdf = PdfFacade::setOptions($options)->loadView('invoices.pdf', compact('invoice'));

        $filename = $invoice->getPdfFilename();
        $output = $pdf->output();

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename),
            'Content-Length' => strlen($output),
            'Cache-Control' => 'no-cache, private',
        ]);
    }
}
