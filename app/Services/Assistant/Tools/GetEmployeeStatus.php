<?php

namespace App\Services\Assistant\Tools;

use App\Models\Attendance;
use App\Models\LeaveRequest;
use App\Models\Task;
use App\Models\TaskWorkLog;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use App\Services\AttendanceDayStatus;
use App\Services\ManagerPerformanceService;
use Carbon\Carbon;

class GetEmployeeStatus extends Tool
{
    public function name(): string
    {
        return 'get_employee_status';
    }

    protected function description(): string
    {
        return 'What one employee is working on: tasks marked in progress or rework, overdue count and last work log. Set view to overview only when the question asks for a summary, task counts, today\'s attendance, rework count or monthly performance. There is no live activity timer.';
    }

    protected function properties(): array
    {
        return [
            'employee_id' => ['type' => 'integer'],
            'view' => ['type' => 'string', 'enum' => ['current_work', 'overview'], 'description' => 'default current_work'],
            'month' => ['type' => 'string', 'description' => 'YYYY-MM for performance in overview, default current month'],
        ];
    }

    protected function required(): array
    {
        return ['employee_id'];
    }

    public function rules(): array
    {
        return ['employee_id' => ['required', 'integer'], 'view' => ['in:current_work,overview'], 'month' => ['date_format:Y-m']];
    }

    public function run(array $args, User $user): ToolResult
    {
        $employee = $this->employees()->find($args['employee_id']);

        if (! $employee) {
            return new ToolResult(['error' => 'No active employee with that id.']);
        }

        $today = Carbon::today()->toDateString();

        $current = Task::query()
            ->whereIn('status', ['in_progress', 'rework'])
            ->where(fn ($q) => $q->where('assigned_to', $employee->id)
                ->orWhereIn('id', fn ($sub) => $sub->select('task_id')->from('task_collaborators')->where('user_id', $employee->id)))
            ->orderBy('due_date')
            ->limit(self::MAX_ROWS)
            ->get();

        $assigned = Task::query()->where('assigned_to', $employee->id)->get(['id', 'status', 'due_date', 'rework_count']);
        $counts = $assigned->countBy('status')->all();
        $overdue = $assigned->filter->isOverdue()->count();

        $log = TaskWorkLog::query()->where('user_id', $employee->id)->with('task:id,title')
            ->orderByDesc('worked_date')->orderByDesc('id')->first();
        $lastLog = $log ? ['date' => $log->worked_date?->toDateString(), 'task' => $log->task?->title, 'status_after' => $log->status_after] : null;

        $tasks = $current->map(fn (Task $task) => [
            'id' => $task->id,
            'title' => $task->title,
            'status' => Task::STATUSES[$task->status] ?? $task->status,
            'due_date' => $task->due_date?->toDateString(),
            'progress' => (int) $task->progress,
            'is_overdue' => $task->isOverdue(),
            '_href' => '/tasks/'.$task->id,
        ])->all();

        $table = $tasks === [] ? [] : [self::table('Marked in progress', [
            self::column('title', 'Task'),
            self::column('status', 'Status'),
            self::column('due_date', 'Due', 'date'),
            self::column('progress', 'Progress', 'progress'),
        ], $tasks)];

        $work = [
            'name' => $employee->name,
            'marked_in_progress' => array_map(fn (array $t) => collect($t)->except(['id', '_href'])->all(), $tasks),
            'overdue' => $overdue,
            'last_work_log' => $lastLog,
        ];

        // A plain "what are they working on" gets the tasks alone, not the whole profile.
        if (($args['view'] ?? 'current_work') === 'current_work') {
            return new ToolResult($work, $table, count($tasks));
        }

        $attendance = Attendance::where('user_id', $employee->id)->whereDate('date', $today)->first();
        $leave = LeaveRequest::where('user_id', $employee->id)->where('status', 'approved')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->first();
        $state = AttendanceDayStatus::for($attendance, $leave);

        $month = isset($args['month']) ? Carbon::createFromFormat('!Y-m', $args['month']) : Carbon::today();
        $performance = app(ManagerPerformanceService::class)->getIndividualUserReport($employee, $month->year, $month->month)['summary'];

        $blocks = [[
            'type' => 'record_card',
            'title' => $employee->name,
            'href' => '/admin/users/'.$employee->id,
            'fields' => [
                ['label' => 'Today', 'value' => ucfirst(str_replace('_', ' ', $state))],
                ['label' => 'Assigned tasks', 'value' => $assigned->count(), 'format' => 'number'],
                ['label' => 'Completed', 'value' => (int) ($counts['completed'] ?? 0), 'format' => 'number'],
                ['label' => 'Overdue', 'value' => $overdue, 'format' => 'number'],
                ['label' => 'Last work log', 'value' => $lastLog ? $lastLog['date'].' · '.$lastLog['task'] : 'None'],
            ],
        ]];

        return new ToolResult($work + [
            'department' => $employee->department,
            'today' => $state,
            'assigned_total' => $assigned->count(),
            'counts_by_status' => $counts,
            'rework_count_total' => (int) $assigned->sum('rework_count'),
            'performance_month' => $month->format('Y-m'),
            'performance' => $performance,
        ], array_merge($blocks, $table), count($tasks));
    }
}
