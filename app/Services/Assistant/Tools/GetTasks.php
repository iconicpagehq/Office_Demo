<?php

namespace App\Services\Assistant\Tools;

use App\Models\Task;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use Carbon\Carbon;
use Illuminate\Validation\Rule;

class GetTasks extends Tool
{
    private const GROUPS = ['status', 'priority', 'employee', 'department'];

    public function name(): string
    {
        return 'get_tasks';
    }

    protected function description(): string
    {
        return 'List or count tasks with progress, status, priority, assignee and due date. All filters are optional.';
    }

    protected function properties(): array
    {
        return [
            'employee_id' => ['type' => 'integer'],
            'project_id' => ['type' => 'integer'],
            'department' => ['type' => 'string'],
            'status' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(Task::STATUSES)]],
            'priority' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(Task::PRIORITIES)]],
            'overdue' => ['type' => 'boolean'],
            'escalated' => ['type' => 'boolean'],
            'due_from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'due_to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'group_by' => ['type' => 'string', 'enum' => self::GROUPS, 'description' => 'Return counts per group'],
            'limit' => ['type' => 'integer'],
        ];
    }

    public function rules(): array
    {
        return [
            'employee_id' => ['integer'],
            'project_id' => ['integer'],
            'department' => ['string', 'max:100'],
            'status' => ['array'],
            'status.*' => [Rule::in(array_keys(Task::STATUSES))],
            'priority' => ['array'],
            'priority.*' => [Rule::in(array_keys(Task::PRIORITIES))],
            'overdue' => ['boolean'],
            'escalated' => ['boolean'],
            'due_from' => ['date_format:Y-m-d'],
            'due_to' => ['date_format:Y-m-d'],
            'group_by' => [Rule::in(self::GROUPS)],
            'limit' => ['integer'],
        ];
    }

    public function run(array $args, User $user): ToolResult
    {
        $query = Task::query()
            ->when(isset($args['employee_id']), fn ($q) => $q->where('assigned_to', $args['employee_id']))
            ->when(isset($args['project_id']), fn ($q) => $q->where('project_id', $args['project_id']))
            ->when(! empty($args['department']), fn ($q) => $q->where('department', $args['department']))
            ->when(! empty($args['status']), fn ($q) => $q->whereIn('status', $args['status']))
            ->when(! empty($args['priority']), fn ($q) => $q->whereIn('priority', $args['priority']))
            ->when(! empty($args['escalated']), fn ($q) => $q->where('is_escalated', true))
            ->when(! empty($args['due_from']), fn ($q) => $q->whereDate('due_date', '>=', $args['due_from']))
            ->when(! empty($args['due_to']), fn ($q) => $q->whereDate('due_date', '<=', $args['due_to']))
            // Same rule as Task::isOverdue().
            ->when(! empty($args['overdue']), fn ($q) => $q
                ->whereDate('due_date', '<', Carbon::today()->toDateString())
                ->whereNotIn('status', ['completed', 'cancelled', 'on_hold']));

        $total = (clone $query)->count();

        if (! empty($args['group_by'])) {
            return $this->grouped($query, $args['group_by'], $total);
        }

        $tasks = $query->with('assignee:id,name')
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')
            ->limit($this->limit($args))
            ->get();

        $rows = $tasks->map(fn (Task $task) => [
            'id' => $task->id,
            'title' => $task->title,
            'assignee' => $task->assignee?->name ?? 'Unassigned',
            'status' => Task::STATUSES[$task->status] ?? $task->status,
            'priority' => Task::PRIORITIES[$task->priority] ?? $task->priority,
            'due_date' => $task->due_date?->toDateString(),
            'progress' => (int) $task->progress,
            'overdue' => $task->isOverdue(),
            '_href' => '/tasks/'.$task->id,
        ])->all();

        $blocks = $rows === [] ? [] : [self::table('Tasks', [
            self::column('title', 'Task'),
            self::column('assignee', 'Assignee'),
            self::column('status', 'Status'),
            self::column('priority', 'Priority'),
            self::column('due_date', 'Due', 'date'),
            self::column('progress', 'Progress', 'progress'),
        ], $rows, $total)];

        $model = array_map(fn (array $row) => collect($row)->except('_href')->all(), $rows);

        return new ToolResult(['total_count' => $total, 'shown' => count($rows), 'tasks' => $model], $blocks, count($rows));
    }

    private function grouped($query, string $by, int $total): ToolResult
    {
        $column = $by === 'employee' ? 'assigned_to' : $by;
        $counts = $query->selectRaw("{$column} as grp, COUNT(*) as total")->groupBy($column)->orderByDesc('total')->pluck('total', 'grp');
        $names = $by === 'employee' ? User::whereIn('id', $counts->keys())->pluck('name', 'id') : collect();

        $rows = $counts->map(fn ($count, $key) => [
            'id' => (string) $key,
            'group' => match ($by) {
                'employee' => $names[$key] ?? 'Unassigned',
                'status' => Task::STATUSES[$key] ?? $key,
                'priority' => Task::PRIORITIES[$key] ?? $key,
                default => $key ?: 'No department',
            },
            'count' => (int) $count,
        ])->values()->all();

        return new ToolResult(
            ['total_count' => $total, 'counts' => $rows],
            $rows === [] ? [] : [self::table('Tasks by '.$by, [self::column('group', ucfirst($by)), self::column('count', 'Tasks', 'number')], $rows)],
            count($rows),
        );
    }
}
