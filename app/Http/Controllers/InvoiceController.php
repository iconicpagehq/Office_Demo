<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInvoiceRequest;
use App\Http\Requests\UpdateInvoiceRequest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Service;
use App\Models\RecurringInvoiceTemplate;
use App\Models\RecurringInvoiceItem;
use App\Services\InvoiceNumberGenerator;
use App\Services\InvoiceEmailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Carbon\Carbon;

class InvoiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $user = Auth::user();

        $query = Invoice::with(['customer', 'project:id,title', 'creator'])->withCount('payments');

        // Data scope. No-op for the admin.
        $query->applyDataScope($user, 'invoices');

        // Apply filters
        if ($request->filled('status')) {
            if ($request->status === 'overdue') {
                $query->overdue();
            } else {
                $query->where('status', $request->status);
            }
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('date_from')) {
            $query->where('invoice_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('invoice_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $invoices = $query->latest('invoice_date')->paginate(8);

        // Get customers for filter dropdown (scoped to user / department)
        $customers = $this->scopedCustomersQuery($user)->orderBy('name')->get();

        // Return empty collection for departments as it is removed
        $departments = collect();

        if ($request->wantsJson()) {
            $summaryBase = Invoice::query()->applyDataScope($user, 'invoices');
            $activeQuery = (clone $summaryBase)->where('status', '!=', 'cancelled');
            $totalCount = (int) (clone $activeQuery)->count();
            $totalBilled = (float) (clone $activeQuery)->sum('total_amount');
            $activeIds = (clone $activeQuery)->pluck('id');
            $totalPaid = $activeIds->isNotEmpty()
                ? (float) InvoicePayment::query()->whereIn('invoice_id', $activeIds)->sum('amount')
                : 0.0;

            $overdueInvoices = (clone $summaryBase)
                ->overdue()
                ->withSum('payments', 'amount')
                ->get(['id', 'total_amount']);
            $overdueCount = $overdueInvoices->count();
            $overdueAmount = (float) $overdueInvoices->sum(
                fn (Invoice $inv) => max(0, (float) $inv->total_amount - (float) ($inv->payments_sum_amount ?? 0))
            );

            $statusCounts = (clone $summaryBase)
                ->selectRaw('status, COUNT(*) as c')
                ->groupBy('status')
                ->pluck('c', 'status');

            return response()->json(['success' => true, 'data' => [
                'invoices' => $invoices->through(fn (Invoice $invoice) => $this->invoiceSummary($invoice)),
                'summary' => [
                    'total_count' => $totalCount,
                    'total_billed' => $totalBilled,
                    'total_paid' => $totalPaid,
                    'outstanding' => max(0, $totalBilled - $totalPaid),
                    'overdue_count' => $overdueCount,
                    'overdue_amount' => $overdueAmount,
                    'paid_count' => (int) ($statusCounts['paid'] ?? 0),
                    'sent_count' => (int) ($statusCounts['sent'] ?? 0),
                    'partial_count' => (int) ($statusCounts['partial'] ?? 0),
                    'draft_count' => (int) ($statusCounts['draft'] ?? 0),
                ],
                'customers' => $customers->map(fn (Customer $customer) => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'company' => $customer->company,
                ])->values(),
                'statuses' => $this->statusOptions(),
                'abilities' => [
                    'create' => $user->can('create', Invoice::class),
                ],
            ]]);
        }

        return view('invoices.index', compact('invoices', 'customers', 'departments'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {

        $this->authorize('create', Invoice::class);

        $user = Auth::user();

        $customers = $this->scopedCustomersQuery($user)->where('status', 'active')->orderBy('name')->get();
        $projectsQuery = Project::query()->whereNotNull('customer_id');
        if (\App\Rbac\DataScope::scopeFor($user, 'customers') !== 'all') {
            $projectsQuery->whereIn('customer_id', $customers->pluck('id'));
        }
        $projects = $projectsQuery->orderBy('title')->get(['id', 'title', 'customer_id', 'client_name', 'status']);
        $services = Service::active()->orderBy('name')->get();

        $departments = collect();
        $defaultDepartmentId = null;

        if (request()->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'customers' => $this->customerOptions($customers),
                'projects' => $this->projectOptions($projects),
                'services' => $this->serviceOptions($services),
                'statuses' => $this->statusOptions(),
                'defaults' => [
                    'invoice_date' => now()->toDateString(),
                    'due_date' => now()->addDays(30)->toDateString(),
                    'payment_terms' => 'Net 30',
                    'status' => 'draft',
                ],
            ]]);
        }

        return view('invoices.create', compact('customers', 'services', 'departments', 'defaultDepartmentId'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreInvoiceRequest $request)
    {

        $this->authorize('create', Invoice::class);

        $data = $request->validated();

        // Customer check
        $customer = Customer::find($data['customer_id']);
        if (!$customer) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Customer not found. Please select a valid customer.',
                    'errors' => ['customer_id' => ['Customer not found. Please select a valid customer.']],
                ], 422);
            }

            return back()->withInput()
                ->with('error', 'Customer not found. Please select a valid customer.');
        }

        // Generate invoice number
        $invoiceNumber = InvoiceNumberGenerator::generate();

        // Calculate totals authoritatively
        $items = $data['items'] ?? [];
        $subtotal = 0;
        foreach ($items as $item) {
            $itemTotal = ($item['quantity'] ?? 0) * ($item['unit_price'] ?? 0);
            $subtotal += $itemTotal;
        }
        $data['subtotal'] = $subtotal;
        $data['tax_amount'] = (float) ($data['tax_amount'] ?? 0);
        $data['discount_amount'] = (float) ($data['discount_amount'] ?? 0);
        $data['total_amount'] = max(0, $subtotal + $data['tax_amount'] - $data['discount_amount']);

        DB::beginTransaction();
        try {
            $invoice = Invoice::create([
                'invoice_number' => $invoiceNumber,
                'customer_id' => $data['customer_id'],
                'project_id' => $data['project_id'] ?? null,
                'brand' => $data['brand'] ?? null,
                // 'department_id' => null, // Removed
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'],
                'subtotal' => $data['subtotal'],
                'tax_amount' => $data['tax_amount'] ?? 0,
                'discount_amount' => $data['discount_amount'] ?? 0,
                'total_amount' => $data['total_amount'],
                'status' => $data['status'] ?? 'draft',
                'payment_terms' => $data['payment_terms'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            // Create invoice items
            foreach ($items as $index => $item) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'service_id' => $item['service_id'] ?? null,
                    'description' => $item['description'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'total' => $item['quantity'] * $item['unit_price'],
                    'item_order' => $index + 1,
                ]);
            }

            // Create recurring invoice template if requested
            $recurringTemplate = null;
            if ($request->has('create_recurring') && $request->create_recurring == '1') {
                $frequency = $request->input('recurring_frequency');
                $startDate = Carbon::parse($request->input('recurring_start_date'));
                $endDate = $request->input('recurring_end_date') ? Carbon::parse($request->input('recurring_end_date')) : null;
                $customIntervalDays = $request->input('recurring_custom_interval_days');

                // Calculate next generation date
                $tempTemplate = new RecurringInvoiceTemplate();
                $tempTemplate->frequency = $frequency;
                $tempTemplate->custom_interval_days = ($frequency === 'custom') ? $customIntervalDays : null;
                $nextGenerationDate = $tempTemplate->calculateNextGenerationDate($startDate);

                // Generate template name
                $customerName = $customer->name;
                $templateName = "Recurring Invoice - {$customerName} - " . ucfirst($frequency);

                $recurringTemplate = RecurringInvoiceTemplate::create([
                    'name' => $templateName,
                    'customer_id' => $data['customer_id'],
                    'brand' => $data['brand'] ?? null,
                    // 'department_id' => null, // Removed
                    'frequency' => $frequency,
                    'custom_interval_days' => ($frequency === 'custom') ? $customIntervalDays : null,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate ? $endDate->toDateString() : null,
                    'next_generation_date' => $nextGenerationDate->toDateString(),
                    'subtotal' => $data['subtotal'],
                    'tax_amount' => $data['tax_amount'] ?? 0,
                    'discount_amount' => $data['discount_amount'] ?? 0,
                    'payment_terms' => $data['payment_terms'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'is_active' => true,
                    'created_by' => Auth::id(),
                ]);

                // Create recurring template items
                foreach ($items as $index => $item) {
                    RecurringInvoiceItem::create([
                        'recurring_template_id' => $recurringTemplate->id,
                        'service_id' => $item['service_id'] ?? null,
                        'description' => $item['description'] ?? null,
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'total' => $item['quantity'] * $item['unit_price'],
                        'item_order' => $index + 1,
                    ]);
                }

                // Link invoice to template
                $invoice->update([
                    'is_recurring' => true,
                    'recurring_template_id' => $recurringTemplate->id,
                ]);
            }

            DB::commit();

            $successMessage = 'Invoice created successfully.';
            if ($recurringTemplate) {
                $successMessage .= ' Recurring invoice template has also been created.';
            }

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $successMessage,
                    'data' => [
                        'id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'redirect' => '/invoices/' . $invoice->id,
                    ],
                ]);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('success', $successMessage);
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create invoice: ' . $e->getMessage(),
                ], 500);
            }

            return back()->withInput()
                ->with('error', 'Failed to create invoice: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Invoice $invoice)
    {

        $this->authorize('view', $invoice);

        // Removed department permission check

        $invoice->load(['customer', 'project:id,title', 'creator', 'items.service', 'payments.creator']); // Removed department from load

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'invoice' => $this->invoiceDetail($invoice, $request->user()),
            ]]);
        }

        return view('invoices.show', compact('invoice'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Invoice $invoice)
    {

        $this->authorize('update', $invoice);

        // Removed department permission check

        // Paid and cancelled invoices stay immutable; draft, sent, partial, and overdue can be revised.
        if (in_array($invoice->status, ['paid', 'cancelled'], true)) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Paid or cancelled invoices cannot be edited.',
                ], 422);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Paid or cancelled invoices cannot be edited.');
        }

        $scopedUser = $request->user();
        $customers = $this->scopedCustomersQuery($scopedUser, $invoice->customer_id)
            ->where(function ($q) use ($invoice) {
                $q->where('status', 'active');
                if ($invoice->customer_id) {
                    $q->orWhere('id', $invoice->customer_id);
                }
            })
            ->orderBy('name')
            ->get();
        $projectsQuery = Project::query()->whereNotNull('customer_id');
        if ($scopedUser && \App\Rbac\DataScope::scopeFor($scopedUser, 'customers') !== 'all') {
            $projectsQuery->whereIn('customer_id', $customers->pluck('id'));
        }
        $projects = $projectsQuery->orderBy('title')->get(['id', 'title', 'customer_id', 'client_name', 'status']);
        $services = Service::active()->orderBy('name')->get();

        $departments = collect(); // Removed departments

        $invoice->load(['customer', 'project:id,title', 'items.service']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'invoice' => $this->invoiceFormData($invoice),
                'customers' => $this->customerOptions($customers),
                'projects' => $this->projectOptions($projects),
                'services' => $this->serviceOptions($services),
                'statuses' => $this->statusOptions(),
            ]]);
        }

        return view('invoices.edit', compact('invoice', 'customers', 'services', 'departments'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateInvoiceRequest $request, Invoice $invoice)
    {

        $this->authorize('update', $invoice);

        // Removed department permission check

        // Keep paid/cancelled accounting records immutable.
        if (in_array($invoice->status, ['paid', 'cancelled'], true)) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Paid or cancelled invoices cannot be edited.',
                ], 422);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Paid or cancelled invoices cannot be edited.');
        }

        $data = $request->validated();

        // Read before the update: deciding whether this is an "approval" needs
        // to know where the invoice came from, not where it ends up.
        $wasAlreadySent = $invoice->status !== 'draft';
        $paidAmount = (float) $invoice->getPaidAmount();

        // Calculate totals authoritatively
        $items = $data['items'] ?? [];
        $subtotal = 0;
        foreach ($items as $item) {
            $itemTotal = ($item['quantity'] ?? 0) * ($item['unit_price'] ?? 0);
            $subtotal += $itemTotal;
        }
        $data['subtotal'] = $subtotal;
        $data['tax_amount'] = (float) ($data['tax_amount'] ?? 0);
        $data['discount_amount'] = (float) ($data['discount_amount'] ?? 0);
        $data['total_amount'] = max(0, $subtotal + $data['tax_amount'] - $data['discount_amount']);

        if ($paidAmount > 0 && $data['total_amount'] < $paidAmount) {
            $message = 'Total amount cannot be less than the already paid amount (' . number_format($paidAmount, 2) . ').';
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'errors' => ['total_amount' => [$message]],
                ], 422);
            }

            return back()->withInput()->withErrors(['total_amount' => $message]);
        }

        DB::beginTransaction();
        try {
            $invoice->update([
                'customer_id' => $data['customer_id'],
                'project_id' => array_key_exists('project_id', $data) ? ($data['project_id'] ?: null) : $invoice->project_id,
                'brand' => $data['brand'] ?? null,
                // 'department_id' => $data['department_id'], // Removed
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'],
                'subtotal' => $data['subtotal'],
                'tax_amount' => $data['tax_amount'] ?? 0,
                'discount_amount' => $data['discount_amount'] ?? 0,
                'total_amount' => $data['total_amount'],
                'status' => $paidAmount > 0 ? $invoice->status : ($data['status'] ?? $invoice->status ?? 'draft'),
                'payment_terms' => $data['payment_terms'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            // Store existing items temporarily before deletion
            $existingItems = $invoice->items()->get();

            // Delete existing items
            $invoice->items()->delete();

            // Create new items
            try {
                foreach ($items as $index => $item) {
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'service_id' => $item['service_id'] ?? null,
                        'description' => $item['description'] ?? null,
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'total' => $item['quantity'] * $item['unit_price'],
                        'item_order' => $index + 1,
                    ]);
                }
            } catch (\Exception $e) {
                // Restore items if creation fails
                foreach ($existingItems as $existingItem) {
                    InvoiceItem::create($existingItem->toArray());
                }
                throw $e;
            }

            if ($paidAmount > 0) {
                $invoice->refresh();
                $invoice->updateStatus();
            }

            DB::commit();

            /*
             | Moving an invoice out of draft is an approval, and an approval
             | means the customer gets the invoice. Queued rather than sent
             | inline so a slow SMTP host cannot roll back the edit the user
             | just made — a failure shows up on the Email Log page instead.
             */
            $emailQueued = false;

            if (! $wasAlreadySent && $invoice->status === 'sent') {
                try {
                    $emailQueued = (new InvoiceEmailService)->queueInvoice($invoice, true, Auth::id()) !== null;
                } catch (\Throwable $e) {
                    // The edit already committed; do not pretend it failed.
                    report($e);
                }
            }

            $successMessage = 'Invoice updated successfully.' . ($emailQueued ? ' Invoice email queued for the customer.' : '');

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $successMessage,
                    'data' => [
                        'id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'redirect' => '/invoices/' . $invoice->id,
                    ],
                ]);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('success', $successMessage);
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update invoice: ' . $e->getMessage(),
                ], 500);
            }

            return back()->withInput()
                ->with('error', 'Failed to update invoice: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Invoice $invoice)
    {

        $this->authorize('delete', $invoice);

        // Removed department permission check

        // Only draft invoices can be deleted
        if ($invoice->status !== 'draft') {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only draft invoices can be deleted.',
                ], 422);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Only draft invoices can be deleted.');
        }

        try {
            $invoice->delete();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Invoice deleted successfully.',
                    'data' => ['redirect' => '/invoices'],
                ]);
            }

            return redirect()->route('invoices.index')
                ->with('success', 'Invoice deleted successfully.');
        } catch (\Exception $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to delete invoice: ' . $e->getMessage(),
                ], 500);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Failed to delete invoice: ' . $e->getMessage());
        }
    }

    /**
     * Send invoice (mark as sent)
     */
    public function send(Request $request, Invoice $invoice)
    {

        $this->authorize('send', $invoice);

        // Removed department permission check

        if ($invoice->status === 'paid' || $invoice->status === 'cancelled') {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot send invoice with status: ' . $invoice->status,
                ], 422);
            }

            return back()->with('error', 'Cannot send invoice with status: ' . $invoice->status);
        }

        /*
         | Sending an invoice now emails it by default. The only way to skip
         | the email is to say so explicitly (send_email=0), which is what the
         | "Mark as Sent" button posts.
         */
        $shouldSendEmail = $request->boolean('send_email', true);

        // Mark as sent if needed (but still allow re-sending emails anytime)
        if ($invoice->status === 'draft') {
            $invoice->status = 'sent';
            $invoice->save();
        }

        if (! $shouldSendEmail) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Invoice marked as sent. No email was sent.',
                    'data' => ['status' => $invoice->status],
                ]);
            }

            return back()->with('success', 'Invoice marked as sent. No email was sent.');
        }

        try {
            $log = (new InvoiceEmailService)->sendInvoiceDirectly($invoice, true, Auth::id());
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Email could not be queued: ' . $errMsg,
                    'data' => ['status' => $invoice->status],
                ], 422);
            }

            return back()
                ->with('error', 'Email could not be queued: ' . $errMsg)
                ->with('invoice_email_popup', ['type' => 'error', 'message' => 'Email could not be queued: ' . $errMsg]);
        }

        // No address on file is a data problem, not a crash: the invoice is
        // still marked sent and the user is told exactly why nothing arrived.
        if ($log === null) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice marked as sent, but no email was sent: the customer has no email address.',
                    'data' => ['status' => $invoice->status],
                ], 422);
            }

            return back()
                ->with('error', 'Invoice marked as sent, but no email was sent: the customer has no email address.')
                ->with('invoice_email_popup', ['type' => 'error', 'message' => 'Customer has no email address on file.']);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Invoice emailed to ' . $log->recipient_email . '.',
                'data' => ['status' => $invoice->status, 'recipient' => $log->recipient_email],
            ]);
        }

        return back()
            ->with('success', 'Invoice emailed to ' . $log->recipient_email . '.')
            ->with('invoice_email_popup', [
                'type' => 'success',
                'message' => 'Invoice emailed to ' . $log->recipient_email . '.',
            ]);
    }

    /**
     * Cancel invoice
     */
    public function cancel(Request $request, Invoice $invoice)
    {

        $this->authorize('cancel', $invoice);

        // Removed department permission check

        if ($invoice->status === 'paid') {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot cancel a paid invoice.',
                ], 422);
            }

            return back()->with('error', 'Cannot cancel a paid invoice.');
        }

        $invoice->status = 'cancelled';
        $invoice->save();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Invoice cancelled successfully.',
                'data' => ['status' => $invoice->status],
            ]);
        }

        return back()->with('success', 'Invoice cancelled successfully.');
    }

    /**
     * Generate and download PDF
     */
    public function pdf(Invoice $invoice)
    {

        $this->authorize('pdf', $invoice);

        // Removed department permission check

        // Ensure storage/fonts directory exists
        $fontsDir = storage_path('fonts');
        if (!is_dir($fontsDir)) {
            mkdir($fontsDir, 0755, true);
        }

        $invoice->load(['customer', 'items.service', 'payments.creator']); // Removed department

        // Configure PDF options before loading view (setOptions expects an array)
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

    private function statusOptions(): array
    {
        return [
            'draft' => 'Draft',
            'sent' => 'Sent',
            'partial' => 'Partial',
            'paid' => 'Paid',
            'overdue' => 'Overdue',
            'cancelled' => 'Cancelled',
        ];
    }

    private function customerOptions($customers): array
    {
        return $customers->map(fn (Customer $customer) => [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'company' => $customer->company,
            'phone' => $customer->phone,
            'brands' => $customer->brands_list ?? [],
        ])->values()->all();
    }

    private function projectOptions($projects): array
    {
        return $projects->map(fn (Project $project) => [
            'id' => $project->id,
            'title' => $project->title,
            'customer_id' => $project->customer_id,
            'client_name' => $project->client_name,
            'status' => $project->status,
        ])->values()->all();
    }

    private function serviceOptions($services): array
    {
        return $services->map(fn (Service $service) => [
            'id' => $service->id,
            'name' => $service->name,
            'rate' => (float) $service->rate,
            'frequency' => $service->frequency,
            'frequency_label' => $service->frequency_label,
        ])->values()->all();
    }

    private function invoiceSummary(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'project_id' => $invoice->project_id,
            'project' => $invoice->project ? [
                'id' => $invoice->project->id,
                'title' => $invoice->project->title,
            ] : null,
            'brand' => $invoice->brand,
            'customer' => $invoice->customer ? [
                'id' => $invoice->customer->id,
                'name' => $invoice->customer->name,
                'email' => $invoice->customer->email,
                'company' => $invoice->customer->company,
                // The WhatsApp send targets this number, so the invoice screen
                // needs it to show what the PDF will be addressed to.
                'phone' => $invoice->customer->phone,
            ] : null,
            'invoice_date' => optional($invoice->invoice_date)->toDateString(),
            'due_date' => optional($invoice->due_date)->toDateString(),
            'total_amount' => (float) $invoice->total_amount,
            'paid_amount' => (float) $invoice->getPaidAmount(),
            'remaining_amount' => (float) $invoice->getRemainingAmount(),
            'status' => $invoice->status,
            'is_overdue' => $invoice->isOverdue(),
            'is_recurring' => (bool) $invoice->is_recurring,
            'payments_count' => $invoice->payments_count ?? $invoice->payments()->count(),
            'created_at' => optional($invoice->created_at)->toIso8601String(),
        ];
    }

    private function invoiceDetail(Invoice $invoice, $user): array
    {
        $deletePaymentProbe = new InvoicePayment();
        $deletePaymentProbe->setRelation('invoice', $invoice);

        return array_merge($this->invoiceSummary($invoice), [
            'payment_terms' => $invoice->payment_terms,
            'notes' => $invoice->notes,
            'subtotal' => (float) $invoice->subtotal,
            'tax_amount' => (float) $invoice->tax_amount,
            'discount_amount' => (float) $invoice->discount_amount,
            'recurring_template_id' => $invoice->recurring_template_id,
            'email_sent_at' => optional($invoice->email_sent_at)->toIso8601String(),
            'email_sent_count' => (int) $invoice->email_sent_count,
            'creator' => $invoice->creator ? ['name' => $invoice->creator->name] : null,
            'paid_amount' => $invoice->getPaidAmount(),
            'remaining_amount' => $invoice->getRemainingAmount(),
            'pdf_filename' => $invoice->getPdfFilename(),
            'items' => $invoice->items->map(fn (InvoiceItem $item) => [
                'id' => $item->id,
                'service_id' => $item->service_id,
                'service_name' => $item->service?->name,
                'service_frequency' => $item->service?->frequency_label,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total' => (float) $item->total,
            ])->values()->all(),
            'payments' => $invoice->payments->map(fn (InvoicePayment $payment) => [
                'id' => $payment->id,
                'amount' => (float) $payment->amount,
                'payment_date' => optional($payment->payment_date)->toDateString(),
                'payment_method' => $payment->payment_method,
                'reference_number' => $payment->reference_number,
                'notes' => $payment->notes,
                'creator_name' => $payment->creator?->name,
                'created_at' => optional($payment->created_at)->toIso8601String(),
            ])->values()->all(),
            'abilities' => [
                'update' => (bool) $user->can('update', $invoice),
                'delete' => (bool) $user->can('delete', $invoice),
                'send' => (bool) $user->can('send', $invoice),
                'cancel' => (bool) $user->can('cancel', $invoice),
                'record_payment' => (bool) $user->can('recordPayment', $invoice),
                'delete_payment' => (bool) $user->can('deletePayment', $deletePaymentProbe),
                'pdf' => (bool) $user->can('pdf', $invoice),
            ],
            'can_send' => in_array($invoice->status, ['draft', 'sent', 'partial', 'paid'], true),
            'can_cancel' => ! in_array($invoice->status, ['paid', 'cancelled'], true),
            'can_delete' => $invoice->status === 'draft',
            'can_edit' => ! in_array($invoice->status, ['paid', 'cancelled'], true),
        ]);
    }

    private function invoiceFormData(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'customer_id' => $invoice->customer_id,
            'project_id' => $invoice->project_id,
            'brand' => $invoice->brand,
            'invoice_date' => optional($invoice->invoice_date)->toDateString(),
            'due_date' => optional($invoice->due_date)->toDateString(),
            'payment_terms' => $invoice->payment_terms,
            'notes' => $invoice->notes,
            'status' => $invoice->status,
            'tax_amount' => (float) $invoice->tax_amount,
            'discount_amount' => (float) $invoice->discount_amount,
            'paid_amount' => $invoice->getPaidAmount(),
            'items' => $invoice->items->map(fn (InvoiceItem $item) => [
                'service_id' => $item->service_id,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
            ])->values()->all(),
        ];
    }

    /**
     * Scope customer dropdowns to what the current user (manager + their team, or own) can access.
     */
    private function scopedCustomersQuery(?\App\Models\User $user, ?int $alwaysIncludeId = null)
    {
        $query = Customer::query();

        if (! $user || \App\Rbac\DataScope::scopeFor($user, 'customers') === 'all') {
            return $query;
        }

        return $query->where(function ($q) use ($user, $alwaysIncludeId) {
            $q->applyDataScope($user, 'customers')
                ->orWhereHas('projects', fn ($pq) => $pq->where('created_by', $user->id))
                ->orWhereHas('convertedLeads', fn ($lq) => $lq->applyDataScope($user, 'leads'));

            if ($alwaysIncludeId) {
                $q->orWhere('id', $alwaysIncludeId);
            }
        });
    }
}
