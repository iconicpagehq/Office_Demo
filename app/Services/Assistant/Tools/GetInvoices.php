<?php

namespace App\Services\Assistant\Tools;

use App\Models\Invoice;
use App\Models\RecurringInvoiceTemplate;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use Illuminate\Validation\Rule;

class GetInvoices extends Tool
{
    private const FILTERS = ['all', 'pending', 'partial', 'overdue', 'paid', 'draft'];

    public function name(): string
    {
        return 'get_invoices';
    }

    protected function description(): string
    {
        return 'Invoices with total, paid and balance, plus totals over every match. "pending" = any balance owed (not draft or cancelled); "partial" = part paid. Set recurring=true for recurring invoice templates.';
    }

    protected function properties(): array
    {
        return [
            'filter' => ['type' => 'string', 'enum' => self::FILTERS],
            'customer_id' => ['type' => 'integer'],
            'from' => ['type' => 'string', 'description' => 'Invoice date from, YYYY-MM-DD'],
            'to' => ['type' => 'string', 'description' => 'Invoice date to, YYYY-MM-DD'],
            'recurring' => ['type' => 'boolean'],
            'limit' => ['type' => 'integer'],
        ];
    }

    public function rules(): array
    {
        return [
            'filter' => [Rule::in(self::FILTERS)],
            'customer_id' => ['integer'],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d'],
            'recurring' => ['boolean'],
            'limit' => ['integer'],
        ];
    }

    public function run(array $args, User $user): ToolResult
    {
        if (! empty($args['recurring'])) {
            return $this->templates($args);
        }

        $filter = $args['filter'] ?? 'all';

        // Filtered in PHP: "partial" and "pending" depend on the payments, not on
        // invoices.status, where "overdue" hides "partial".
        $invoices = Invoice::query()
            ->with('customer:id,name,company')
            ->withSum('payments as paid_sum', 'amount')
            ->when(isset($args['customer_id']), fn ($q) => $q->where('customer_id', $args['customer_id']))
            ->when(! empty($args['from']), fn ($q) => $q->whereDate('invoice_date', '>=', $args['from']))
            ->when(! empty($args['to']), fn ($q) => $q->whereDate('invoice_date', '<=', $args['to']))
            ->orderByDesc('invoice_date')->orderByDesc('id')
            ->get()
            ->map(function (Invoice $invoice) {
                $total = (float) $invoice->total_amount;
                $paid = (float) $invoice->paid_sum;

                // Marked paid with no payment rows counts in full, as on the Finance screen.
                if ($invoice->status === 'paid' && $paid <= 0) {
                    $paid = $total;
                }

                $owed = in_array($invoice->status, ['draft', 'cancelled', 'paid'], true) ? 0.0 : max(0, round($total - $paid, 2));

                return [
                    'id' => $invoice->id,
                    'number' => $invoice->invoice_number,
                    'customer' => $invoice->customer?->company ?: $invoice->customer?->name,
                    'invoice_date' => $invoice->invoice_date?->toDateString(),
                    'due_date' => $invoice->due_date?->toDateString(),
                    'status' => $invoice->status,
                    'total' => round($total, 2),
                    'paid' => round($paid, 2),
                    'balance' => $owed,
                    'overdue' => $invoice->isOverdue(),
                    '_href' => '/invoices/'.$invoice->id,
                ];
            })
            ->filter(fn (array $row) => match ($filter) {
                'pending' => $row['balance'] > 0,
                'partial' => $row['balance'] > 0 && $row['paid'] > 0,
                'overdue' => $row['overdue'],
                'paid' => $row['status'] === 'paid',
                'draft' => $row['status'] === 'draft',
                default => true,
            })
            ->values();

        $totals = [
            'count' => $invoices->count(),
            'total_amount' => round($invoices->sum('total'), 2),
            'paid_amount' => round($invoices->sum('paid'), 2),
            'balance_due' => round($invoices->sum('balance'), 2),
        ];

        $rows = $invoices->take($this->limit($args))->all();

        $blocks = [self::kpi([
            ['label' => 'Invoices', 'value' => $totals['count'], 'format' => 'number'],
            ['label' => 'Billed', 'value' => $totals['total_amount'], 'format' => 'money'],
            ['label' => 'Paid', 'value' => $totals['paid_amount'], 'format' => 'money'],
            ['label' => 'Balance due', 'value' => $totals['balance_due'], 'format' => 'money'],
        ])];

        if ($rows !== []) {
            $blocks[] = self::table('Invoices', [
                self::column('number', 'Invoice'), self::column('customer', 'Customer'),
                self::column('due_date', 'Due', 'date'), self::column('status', 'Status'),
                self::column('total', 'Total', 'money'), self::column('paid', 'Paid', 'money'),
                self::column('balance', 'Balance', 'money'),
            ], $rows, $totals['count']);
        }

        return new ToolResult([
            'filter' => $filter,
            'totals' => $totals,
            'shown' => count($rows),
            'invoices' => array_map(fn (array $r) => collect($r)->except('_href')->all(), $rows),
        ], $blocks, count($rows));
    }

    private function templates(array $args): ToolResult
    {
        $query = RecurringInvoiceTemplate::query()->with('customer:id,name,company')
            ->when(isset($args['customer_id']), fn ($q) => $q->where('customer_id', $args['customer_id']));

        $total = (clone $query)->count();

        $rows = $query->orderBy('next_generation_date')->limit($this->limit($args))->get()->map(fn (RecurringInvoiceTemplate $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'customer' => $t->customer?->company ?: $t->customer?->name,
            'frequency' => $t->frequency,
            'next_date' => $t->next_generation_date?->toDateString(),
            'amount' => round((float) $t->subtotal + (float) $t->tax_amount - (float) $t->discount_amount, 2),
            'active' => $t->is_active ? 'Yes' : 'No',
            '_href' => '/recurring-invoices/'.$t->id,
        ])->all();

        return new ToolResult(
            ['total_count' => $total, 'templates' => array_map(fn (array $r) => collect($r)->except('_href')->all(), $rows)],
            $rows === [] ? [] : [self::table('Recurring invoices', [
                self::column('name', 'Name'), self::column('customer', 'Customer'), self::column('frequency', 'Frequency'),
                self::column('next_date', 'Next', 'date'), self::column('amount', 'Amount', 'money'), self::column('active', 'Active'),
            ], $rows, $total)],
            count($rows),
        );
    }
}
