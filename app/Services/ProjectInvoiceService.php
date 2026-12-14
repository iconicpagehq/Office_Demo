<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\Project;
use App\Models\ProjectPayment;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class ProjectInvoiceService
{
    /**
     * Automatically create a linked invoice when a project is created for a customer.
     * Returns the existing linked invoice if one was already generated for the project.
     */
    public static function ensureForProject(
        Project $project,
        int $actorId,
        float $initialPaidAmount = 0.0,
        ?string $paymentDate = null,
        array $serviceIds = [],
        ?string $otherServiceName = null,
        float $otherServiceAmount = 0.0
    ): ?Invoice {
        if (! $project->customer_id) {
            return null;
        }

        $existing = Invoice::query()
            ->where('project_id', $project->id)
            ->orderBy('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        $dealValue = max(0.0, round((float) ($project->deal_value ?? 0), 2));
        $invoiceDateCarbon = $project->start_date
            ? Carbon::parse($project->start_date)
            : Carbon::today();
        $dueDateCarbon = $project->due_date
            ? Carbon::parse($project->due_date)
            : null;
        if (! $dueDateCarbon || $dueDateCarbon->lt($invoiceDateCarbon)) {
            $dueDateCarbon = $invoiceDateCarbon->copy()->addDays(30);
        }

        $paidAmount = max(0.0, round($initialPaidAmount, 2));
        $appliedPayment = $dealValue > 0 ? min($paidAmount, $dealValue) : 0.0;

        $status = 'draft';
        if ($dealValue > 0 && $appliedPayment >= $dealValue) {
            $status = 'paid';
        } elseif ($appliedPayment > 0) {
            $status = 'partial';
        }

        $project->loadMissing('customer:id,name,company');
        $brand = $project->client_name
            ?: $project->customer?->company
            ?: $project->customer?->name;

        $itemDescription = $project->description
            ? "{$project->title} — {$project->description}"
            : $project->title;

        $selectedServices = ! empty($serviceIds)
            ? \App\Models\Service::query()->whereIn('id', $serviceIds)->get()->sortBy(fn ($s) => array_search($s->id, $serviceIds, true))->values()
            : collect();
        $otherName = trim((string) ($otherServiceName ?? ''));
        $otherAmount = max(0.0, round($otherServiceAmount, 2));

        return DB::transaction(function () use (
            $project,
            $actorId,
            $dealValue,
            $invoiceDateCarbon,
            $dueDateCarbon,
            $appliedPayment,
            $paymentDate,
            $status,
            $brand,
            $itemDescription,
            $selectedServices,
            $otherName,
            $otherAmount
        ) {
            $subtotal = $dealValue;
            $discountAmount = 0.0;
            $itemsToCreate = [];

            foreach ($selectedServices as $svc) {
                $rate = max(0.0, round((float) $svc->rate, 2));
                $itemsToCreate[] = [
                    'service_id' => $svc->id,
                    'description' => mb_substr("{$svc->name} ({$svc->frequency_label})", 0, 1000),
                    'quantity' => 1,
                    'unit_price' => $rate,
                    'total' => $rate,
                ];
            }

            if ($otherName !== '') {
                $itemsToCreate[] = [
                    'service_id' => null,
                    'description' => mb_substr($otherName, 0, 1000),
                    'quantity' => 1,
                    'unit_price' => $otherAmount,
                    'total' => $otherAmount,
                ];
            }

            if (count($itemsToCreate) === 1) {
                $itemsToCreate[0]['unit_price'] = $dealValue;
                $itemsToCreate[0]['total'] = $dealValue;
                $subtotal = $dealValue;
            } elseif (count($itemsToCreate) > 1) {
                $servicesTotal = round(array_sum(array_column($itemsToCreate, 'total')), 2);
                if ($servicesTotal > $dealValue) {
                    $subtotal = $servicesTotal;
                    $discountAmount = round($servicesTotal - $dealValue, 2);
                } elseif ($dealValue > $servicesTotal) {
                    $extra = round($dealValue - $servicesTotal, 2);
                    $itemsToCreate[] = [
                        'service_id' => null,
                        'description' => mb_substr($itemDescription, 0, 1000),
                        'quantity' => 1,
                        'unit_price' => $extra,
                        'total' => $extra,
                    ];
                    $subtotal = $dealValue;
                } else {
                    $subtotal = $dealValue;
                }
            } else {
                $itemsToCreate[] = [
                    'service_id' => null,
                    'description' => mb_substr($itemDescription, 0, 1000),
                    'quantity' => 1,
                    'unit_price' => $dealValue,
                    'total' => $dealValue,
                ];
            }

            $invoice = Invoice::create([
                'invoice_number' => InvoiceNumberGenerator::generate(),
                'customer_id' => $project->customer_id,
                'project_id' => $project->id,
                'brand' => $brand ?: null,
                'invoice_date' => $invoiceDateCarbon->toDateString(),
                'due_date' => $dueDateCarbon->toDateString(),
                'subtotal' => $subtotal,
                'tax_amount' => 0,
                'discount_amount' => $discountAmount,
                'total_amount' => $dealValue,
                'status' => $status,
                'payment_terms' => 'Net 30',
                'notes' => "Auto-generated from project: {$project->title}",
                'created_by' => $actorId,
            ]);

            foreach ($itemsToCreate as $idx => $itemRow) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'service_id' => $itemRow['service_id'],
                    'description' => $itemRow['description'],
                    'quantity' => $itemRow['quantity'],
                    'unit_price' => $itemRow['unit_price'],
                    'total' => $itemRow['total'],
                    'item_order' => $idx + 1,
                ]);
            }

            if ($appliedPayment > 0) {
                InvoicePayment::create([
                    'invoice_id' => $invoice->id,
                    'amount' => $appliedPayment,
                    'payment_date' => $paymentDate
                        ? Carbon::parse($paymentDate)->toDateString()
                        : $invoiceDateCarbon->toDateString(),
                    'payment_method' => 'Bank Transfer',
                    'notes' => 'Booked upfront on project creation',
                    'created_by' => $actorId,
                ]);

                $invoice->refresh();
                $invoice->updateStatus();
            }

            return $invoice->fresh(['items', 'payments']);
        });
    }

    /**
     * Mirror a booked project payment onto its open auto-generated project invoice, if any.
     */
    public static function syncProjectPayment(Project $project, ProjectPayment $payment, int $actorId): void
    {
        $invoice = Invoice::query()
            ->where('project_id', $project->id)
            ->where('status', '!=', 'cancelled')
            ->latest('id')
            ->first();

        if (! $invoice) {
            return;
        }

        $remaining = (float) $invoice->getRemainingAmount();
        $amountToApply = min(round((float) $payment->amount, 2), round($remaining, 2));
        if ($amountToApply <= 0) {
            return;
        }

        $methodMap = [
            'bank_transfer' => 'Bank Transfer',
            'upi' => 'UPI',
            'card' => 'Card',
            'cash' => 'Cash',
            'cheque' => 'Cheque',
            'other' => 'Other',
        ];

        DB::transaction(function () use ($invoice, $payment, $amountToApply, $actorId, $methodMap) {
            InvoicePayment::create([
                'invoice_id' => $invoice->id,
                'amount' => $amountToApply,
                'payment_date' => optional($payment->payment_date)->toDateString() ?? now()->toDateString(),
                'payment_method' => $methodMap[$payment->payment_method] ?? 'Bank Transfer',
                'notes' => $payment->label ?: $payment->notes ?: 'Booked from project',
                'created_by' => $actorId,
            ]);

            $invoice->refresh();
            $invoice->updateStatus();
        });
    }

    /**
     * Create a paid invoice for a direct/retainer payment booked on a customer without a project.
     */
    public static function createForDirectPayment(\App\Models\Customer $customer, ProjectPayment $payment, int $actorId): Invoice
    {
        $amount = max(0.0, round((float) $payment->amount, 2));
        $paymentDate = optional($payment->payment_date)->toDateString() ?? now()->toDateString();
        $brand = $customer->company ?: $customer->name;
        $label = trim((string) ($payment->label ?: '')) ?: (ucfirst((string) $payment->payment_type) . ' payment');

        $methodMap = [
            'bank_transfer' => 'Bank Transfer',
            'upi' => 'UPI',
            'card' => 'Card',
            'cash' => 'Cash',
            'cheque' => 'Cheque',
            'other' => 'Other',
        ];

        return DB::transaction(function () use ($customer, $payment, $actorId, $amount, $paymentDate, $brand, $label, $methodMap) {
            $invoice = Invoice::create([
                'invoice_number' => InvoiceNumberGenerator::generate(),
                'customer_id' => $customer->id,
                'project_id' => null,
                'brand' => $brand ?: null,
                'invoice_date' => $paymentDate,
                'due_date' => $paymentDate,
                'subtotal' => $amount,
                'tax_amount' => 0,
                'discount_amount' => 0,
                'total_amount' => $amount,
                'status' => $amount > 0 ? 'paid' : 'draft',
                'payment_terms' => 'Due on Receipt',
                'notes' => $payment->notes ?: "Auto-generated from client payment ({$label})",
                'created_by' => $actorId,
            ]);

            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'service_id' => null,
                'description' => mb_substr($label, 0, 1000),
                'quantity' => 1,
                'unit_price' => $amount,
                'total' => $amount,
                'item_order' => 1,
            ]);

            if ($amount > 0) {
                InvoicePayment::create([
                    'invoice_id' => $invoice->id,
                    'amount' => $amount,
                    'payment_date' => $paymentDate,
                    'payment_method' => $methodMap[$payment->payment_method] ?? 'Bank Transfer',
                    'notes' => $payment->notes ?: $label,
                    'created_by' => $actorId,
                ]);

                $invoice->refresh();
                $invoice->updateStatus();
            }

            return $invoice->fresh(['items', 'payments']);
        });
    }

    /**
     * Shared FormRequest validation rules for creating and editing invoices.
     */
    public static function validateInvoicePayload(Validator $validator, FormRequest $request): void
    {
        $items = (array) $request->input('items', []);
        $computedSubtotal = 0.0;

        foreach ($items as $index => $item) {
            if (empty($item['service_id']) && empty($item['description'])) {
                $validator->errors()->add("items.{$index}.description", 'Either service or description is required for each item.');
            }
            $computedSubtotal += (float) ($item['quantity'] ?? 0) * (float) ($item['unit_price'] ?? 0);
        }

        $subtotal = $request->filled('subtotal') ? (float) $request->input('subtotal') : $computedSubtotal;
        $discountAmount = (float) ($request->input('discount_amount', 0) ?? 0);
        if ($discountAmount > $subtotal) {
            $validator->errors()->add('discount_amount', 'Discount amount cannot exceed subtotal.');
        }

        $projectId = $request->input('project_id');
        $customerId = $request->input('customer_id');
        if (! empty($projectId) && ! empty($customerId)) {
            $project = Project::query()->select(['id', 'customer_id'])->find($projectId);
            if ($project && $project->customer_id !== null && (int) $project->customer_id !== (int) $customerId) {
                $validator->errors()->add('project_id', 'Selected project belongs to a different customer.');
            }
        }
    }
}
