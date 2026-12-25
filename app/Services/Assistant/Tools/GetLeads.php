<?php

namespace App\Services\Assistant\Tools;

use App\Models\Lead;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use Illuminate\Validation\Rule;

class GetLeads extends Tool
{
    /** The names the Leads screens use for the stored values. */
    public const STATUSES = [
        'new' => 'New',
        'contacted' => 'Called',
        'follow_up' => 'Called not picked',
        'interested' => 'Zoom meet done',
        'qualified' => 'Quotation proposal sent',
        'won' => 'Won',
        'lost' => 'Dead',
    ];

    public function name(): string
    {
        return 'get_leads';
    }

    protected function description(): string
    {
        $statuses = implode(', ', array_map(fn (string $value, string $label) => "{$value} = {$label}", array_keys(self::STATUSES), self::STATUSES));

        return "List or count sales leads, newest first. All filters are optional. Status values and the names people use for them: {$statuses}.";
    }

    protected function properties(): array
    {
        return [
            'status' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(self::STATUSES)]],
            'employee_id' => ['type' => 'integer', 'description' => 'Assigned to this employee'],
            'created_from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'created_to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'search' => ['type' => 'string', 'description' => 'Part of a lead or company name'],
            'limit' => ['type' => 'integer'],
        ];
    }

    public function rules(): array
    {
        return [
            'status' => ['array'],
            'status.*' => [Rule::in(array_keys(self::STATUSES))],
            'employee_id' => ['integer'],
            'created_from' => ['date_format:Y-m-d'],
            'created_to' => ['date_format:Y-m-d'],
            'search' => ['string', 'max:100'],
            'limit' => ['integer'],
        ];
    }

    public function run(array $args, User $user): ToolResult
    {
        $statuses = $args['status'] ?? [];

        // Older rows use "converted" for a won lead.
        if (in_array('won', $statuses, true)) {
            $statuses[] = 'converted';
        }

        $query = Lead::query()
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when(! empty($args['search']), fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$args['search'].'%')
                ->orWhere('company', 'like', '%'.$args['search'].'%')))
            ->when(isset($args['employee_id']), fn ($q) => $q->where('assigned_to', $args['employee_id']))
            ->when(! empty($args['created_from']), fn ($q) => $q->whereDate('created_at', '>=', $args['created_from']))
            ->when(! empty($args['created_to']), fn ($q) => $q->whereDate('created_at', '<=', $args['created_to']));

        $total = (clone $query)->count();

        // Phone numbers and email addresses are deliberately not read out.
        $rows = $query->with('assignedUser:id,name')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($this->limit($args))
            ->get()
            ->map(fn (Lead $lead) => [
                'id' => $lead->id,
                'name' => $lead->name,
                'company' => $this->short($lead->company, 80),
                'status' => self::STATUSES[$lead->status === 'converted' ? 'won' : $lead->status] ?? $lead->status,
                'assignee' => $lead->assignedUser?->name ?? 'Unassigned',
                'created' => $lead->created_at?->toDateString(),
                '_href' => '/leads/'.$lead->id,
            ])->all();

        $blocks = $rows === [] ? [] : [self::table('Leads', [
            self::column('name', 'Lead'),
            self::column('company', 'Company'),
            self::column('status', 'Status'),
            self::column('assignee', 'Assignee'),
            self::column('created', 'Added', 'date'),
        ], $rows, $total)];

        $model = array_map(fn (array $row) => collect($row)->except('_href')->all(), $rows);

        return new ToolResult(['total_count' => $total, 'shown' => count($rows), 'leads' => $model], $blocks, count($rows));
    }
}
