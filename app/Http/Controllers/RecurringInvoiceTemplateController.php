<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreRecurringInvoiceTemplateRequest;
use App\Http\Requests\UpdateRecurringInvoiceTemplateRequest;
use App\Models\RecurringInvoiceTemplate;
use App\Models\RecurringInvoiceItem;
use App\Models\Customer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

use App\Services\RecurringInvoiceService;

class RecurringInvoiceTemplateController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, RecurringInvoiceService $recurringService)
    {
        $this->authorize('viewAny', RecurringInvoiceTemplate::class);

        // Auto-generate any due templates so overdue templates are never stuck
        $recurringService->processDueTemplates();

        $templates = RecurringInvoiceTemplate::with(['customer', 'creator'])
            ->applyDataScope($request->user(), 'recurring_invoices')
            ->latest()
            ->paginate(15);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'templates' => $templates->through(fn (RecurringInvoiceTemplate $template) => $this->templateSummary($template)),
                'frequencies' => $this->frequencyOptions(),
                'abilities' => [
                    'create' => $request->user()->can('create', RecurringInvoiceTemplate::class),
                ],
            ]]);
        }

        return view('recurring-invoices.index', compact('templates'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {

        $this->authorize('create', RecurringInvoiceTemplate::class);

        $customers = Customer::where('status', 'active')->orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'customers' => $this->customerOptions($customers),
                'frequencies' => $this->frequencyOptions(),
                'defaults' => [
                    'start_date' => now()->toDateString(),
                    'frequency' => 'monthly',
                    'custom_interval_days' => 30,
                ],
            ]]);
        }

        return view('recurring-invoices.create', compact('customers'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreRecurringInvoiceTemplateRequest $request)
    {

        $this->authorize('create', RecurringInvoiceTemplate::class);

        $data = $request->validated();

        // Calculate totals if not provided
        $items = $data['items'] ?? [];
        if (!isset($data['subtotal'])) {
            $subtotal = 0;
            foreach ($items as $item) {
                $itemTotal = ($item['quantity'] ?? 0) * ($item['unit_price'] ?? 0);
                $subtotal += $itemTotal;
            }
            $data['subtotal'] = $subtotal;
            $data['tax_amount'] = $data['tax_amount'] ?? 0;
            $data['discount_amount'] = $data['discount_amount'] ?? 0;
        }

        // Calculate next generation date
        $startDate = Carbon::parse($data['start_date']);
        $template = new RecurringInvoiceTemplate();
        $template->frequency = $data['frequency'];
        $template->custom_interval_days = $data['custom_interval_days'] ?? null;
        
        // If start_date is in the past, calculate from today instead
        // to avoid immediate generation on next command run
        $baseDate = $startDate->isPast() ? Carbon::now() : $startDate;
        $nextGenerationDate = $template->calculateNextGenerationDate($baseDate);

        DB::beginTransaction();
        try {
            $template = RecurringInvoiceTemplate::create([
                'name' => $data['name'],
                'customer_id' => $data['customer_id'],
                'frequency' => $data['frequency'],
                'custom_interval_days' => $data['custom_interval_days'] ?? null,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'] ?? null,
                'next_generation_date' => $nextGenerationDate->toDateString(),
                'subtotal' => $data['subtotal'],
                'tax_amount' => $data['tax_amount'] ?? 0,
                'discount_amount' => $data['discount_amount'] ?? 0,
                'payment_terms' => $data['payment_terms'] ?? null,
                'notes' => $data['notes'] ?? null,
                'is_active' => true,
                'created_by' => Auth::id(),
            ]);

            // Create template items
            foreach ($items as $index => $item) {
                RecurringInvoiceItem::create([
                    'recurring_template_id' => $template->id,
                    'service_id' => $item['service_id'] ?? null,
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'total' => $item['quantity'] * $item['unit_price'],
                    'item_order' => $index,
                ]);
            }

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Recurring invoice template created successfully.',
                    'data' => [
                        'id' => $template->id,
                        'redirect' => '/recurring-invoices/' . $template->id,
                    ],
                ]);
            }

            return redirect()->route('recurring-invoices.show', $template)
                ->with('success', 'Recurring invoice template created successfully.');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create template: ' . $e->getMessage(),
                ], 500);
            }

            return back()->withInput()
                ->with('error', 'Failed to create template: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, RecurringInvoiceTemplate $template)
    {

        $this->authorize('view', $template);

        $template->load(['customer', 'creator', 'items', 'invoices']);
        
        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'template' => $this->templateDetail($template, $request->user()),
            ]]);
        }

        return view('recurring-invoices.show', compact('template'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, RecurringInvoiceTemplate $template)
    {

        $this->authorize('update', $template);

        $customers = Customer::where('status', 'active')->orderBy('name')->get();
        $template->load(['items']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'template' => $this->templateFormData($template),
                'customers' => $this->customerOptions($customers),
                'frequencies' => $this->frequencyOptions(),
            ]]);
        }

        return view('recurring-invoices.edit', compact('template', 'customers'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateRecurringInvoiceTemplateRequest $request, RecurringInvoiceTemplate $template)
    {

        $this->authorize('update', $template);

        $data = $request->validated();

        // Calculate totals if not provided
        $items = $data['items'] ?? [];
        if (!isset($data['subtotal'])) {
            $subtotal = 0;
            foreach ($items as $item) {
                $itemTotal = ($item['quantity'] ?? 0) * ($item['unit_price'] ?? 0);
                $subtotal += $itemTotal;
            }
            $data['subtotal'] = $subtotal;
            $data['tax_amount'] = $data['tax_amount'] ?? 0;
            $data['discount_amount'] = $data['discount_amount'] ?? 0;
        }

        // Recalculate next generation date if frequency or start_date changed
        if (isset($data['frequency']) || isset($data['start_date'])) {
            $startDate = Carbon::parse($data['start_date'] ?? $template->start_date);
            $tempTemplate = clone $template;
            $tempTemplate->frequency = $data['frequency'] ?? $template->frequency;
            $tempTemplate->custom_interval_days = $data['custom_interval_days'] ?? $template->custom_interval_days;
            $nextGenerationDate = $tempTemplate->calculateNextGenerationDate($startDate);
            $data['next_generation_date'] = $nextGenerationDate->toDateString();
        }

        DB::beginTransaction();
        try {
            $template->update([
                'name' => $data['name'],
                'customer_id' => $data['customer_id'],
                'frequency' => $data['frequency'],
                'custom_interval_days' => $data['custom_interval_days'] ?? null,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'] ?? null,
                'next_generation_date' => $data['next_generation_date'] ?? $template->next_generation_date,
                'subtotal' => $data['subtotal'],
                'tax_amount' => $data['tax_amount'] ?? 0,
                'discount_amount' => $data['discount_amount'] ?? 0,
                'payment_terms' => $data['payment_terms'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            // Delete existing items and create new ones
            $template->items()->delete();
            foreach ($items as $index => $item) {
                RecurringInvoiceItem::create([
                    'recurring_template_id' => $template->id,
                    'service_id' => $item['service_id'] ?? null,
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'total' => $item['quantity'] * $item['unit_price'],
                    'item_order' => $index,
                ]);
            }

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Recurring invoice template updated successfully.',
                    'data' => [
                        'id' => $template->id,
                        'redirect' => '/recurring-invoices/' . $template->id,
                    ],
                ]);
            }

            return redirect()->route('recurring-invoices.show', $template)
                ->with('success', 'Recurring invoice template updated successfully.');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update template: ' . $e->getMessage(),
                ], 500);
            }

            return back()->withInput()
                ->with('error', 'Failed to update template: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, RecurringInvoiceTemplate $template)
    {

        $this->authorize('delete', $template);

        try {
            $template->delete();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Recurring invoice template deleted successfully.',
                    'data' => ['redirect' => '/recurring-invoices'],
                ]);
            }

            return redirect()->route('recurring-invoices.index')
                ->with('success', 'Recurring invoice template deleted successfully.');
        } catch (\Exception $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to delete template: ' . $e->getMessage(),
                ], 500);
            }

            return redirect()->route('recurring-invoices.show', $template)
                ->with('error', 'Failed to delete template: ' . $e->getMessage());
        }
    }

    /**
     * Toggle template active status
     */
    public function toggle(Request $request, RecurringInvoiceTemplate $template)
    {

        $this->authorize('toggle', $template);

        $template->is_active = !$template->is_active;
        $template->save();

        $message = $template->is_active ? 'Template activated.' : 'Template deactivated.';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['is_active' => (bool) $template->is_active],
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Manually generate an invoice from a recurring template immediately.
     */
    public function generate(Request $request, RecurringInvoiceTemplate $template, RecurringInvoiceService $recurringService)
    {
        $this->authorize('generate', $template);

        if (!$template->is_active) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Cannot generate invoice from an inactive template.'], 422);
            }

            return back()->with('error', 'Cannot generate invoice from an inactive template.');
        }

        try {
            $invoice = $recurringService->generateFromTemplate($template);

            $message = "Invoice {$invoice->invoice_number} generated successfully and email dispatched to customer.";

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => [
                        'invoice_id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'redirect' => '/invoices/' . $invoice->id,
                    ],
                ]);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('success', $message);
        } catch (\Throwable $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to generate invoice: ' . $e->getMessage(),
                ], 500);
            }

            return back()->with('error', 'Failed to generate invoice: ' . $e->getMessage());
        }
    }

    private function frequencyOptions(): array
    {
        return [
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
            'yearly' => 'Yearly',
            'custom' => 'Custom Interval',
        ];
    }

    private function customerOptions($customers): array
    {
        return $customers->map(fn (Customer $customer) => [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'company' => $customer->company,
        ])->values()->all();
    }

    private function templateSummary(RecurringInvoiceTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'customer' => $template->customer ? [
                'id' => $template->customer->id,
                'name' => $template->customer->name,
                'email' => $template->customer->email,
            ] : null,
            'brand' => $template->brand,
            'frequency' => $template->frequency,
            'frequency_label' => ucfirst($template->frequency ?? 'monthly'),
            'custom_interval_days' => $template->custom_interval_days,
            'start_date' => optional($template->start_date)->toDateString(),
            'end_date' => optional($template->end_date)->toDateString(),
            'next_generation_date' => optional($template->next_generation_date)->toDateString(),
            'subtotal' => (float) $template->subtotal,
            'tax_amount' => (float) $template->tax_amount,
            'discount_amount' => (float) $template->discount_amount,
            'total_amount' => max(0, (float) $template->subtotal + (float) $template->tax_amount - (float) $template->discount_amount),
            'is_active' => (bool) $template->is_active,
            'invoices_count' => $template->invoices_count ?? $template->invoices()->count(),
            'created_at' => optional($template->created_at)->toIso8601String(),
        ];
    }

    private function templateDetail(RecurringInvoiceTemplate $template, $user): array
    {
        return array_merge($this->templateSummary($template), [
            'payment_terms' => $template->payment_terms,
            'notes' => $template->notes,
            'creator' => $template->creator ? ['name' => $template->creator->name] : null,
            'items' => $template->items->map(fn (RecurringInvoiceItem $item) => [
                'id' => $item->id,
                'service_id' => $item->service_id,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total' => (float) $item->total,
            ])->values()->all(),
            'invoices' => $template->invoices
                ->sortByDesc('invoice_date')
                ->values()
                ->map(fn ($invoice) => [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => optional($invoice->invoice_date)->toDateString(),
                    'due_date' => optional($invoice->due_date)->toDateString(),
                    'total_amount' => (float) $invoice->total_amount,
                    'status' => $invoice->status,
                ])->all(),
            'abilities' => [
                'update' => (bool) $user->can('update', $template),
                'delete' => (bool) $user->can('delete', $template),
                'toggle' => (bool) $user->can('toggle', $template),
                'generate' => (bool) $user->can('generate', $template),
            ],
        ]);
    }

    private function templateFormData(RecurringInvoiceTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'customer_id' => $template->customer_id,
            'frequency' => $template->frequency,
            'custom_interval_days' => $template->custom_interval_days,
            'start_date' => optional($template->start_date)->toDateString(),
            'end_date' => optional($template->end_date)->toDateString(),
            'payment_terms' => $template->payment_terms,
            'notes' => $template->notes,
            'tax_amount' => (float) $template->tax_amount,
            'discount_amount' => (float) $template->discount_amount,
            'items' => $template->items->map(fn (RecurringInvoiceItem $item) => [
                'service_id' => $item->service_id,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
            ])->values()->all(),
        ];
    }
}
