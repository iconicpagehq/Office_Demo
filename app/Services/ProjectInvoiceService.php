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
        ?string $paymentDate = null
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
            $itemDescription
        ) {
            $invoice = Invoice::create([
                'invoice_number' => InvoiceNumberGenerator::generate(),
                'customer_id' => $project->customer_id,
                'project_id' => $project->id,
                'brand' => $brand ?: null,
                'invoice_date' => $invoiceDateCarbon->toDateString(),
                'due_date' => $dueDateCarbon->toDateString(),
                'subtotal' => $dealValue,
                'tax_amount' => 0,
                'discount_amount' => 0,
                'total_amount' => $dealValue,
                'status' => $status,
                'payment_terms' => 'Net 30',
                'notes' => "Auto-generated from project: {$project->title}",
                'created_by' => $actorId,
            ]);

            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'service_id' => null,
                'description' => mb_substr($itemDescription, 0, 1000),
                'quantity' => 1,
                'unit_price' => $dealValue,
                'total' => $dealValue,
                'item_order' => 1,
            ]);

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
