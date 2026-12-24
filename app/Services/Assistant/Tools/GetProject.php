<?php

namespace App\Services\Assistant\Tools;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Assistant\ToolResult;

class GetProject extends Tool
{
    public function name(): string
    {
        return 'get_project';
    }

    protected function description(): string
    {
        return 'Progress of one project: work and payment progress, state, milestones, deliverables, latest updates, team and tasks that are blocked, in rework or on hold.';
    }

    protected function properties(): array
    {
        return ['project_id' => ['type' => 'integer']];
    }

    protected function required(): array
    {
        return ['project_id'];
    }

    public function rules(): array
    {
        return ['project_id' => ['required', 'integer']];
    }

    public function run(array $args, User $user): ToolResult
    {
        $project = Project::with(['tasks.assignee:id,name', 'payments', 'milestones', 'deliverables', 'members:id,name', 'customer:id,name,company'])
            ->find($args['project_id']);

        if (! $project) {
            return new ToolResult(['error' => 'No project with that id.']);
        }

        $work = $project->completionPercentage();
        $paid = $project->paymentPercent();
        $client = $project->customer?->company ?: $project->customer?->name ?: $project->client_name;

        $stuck = $project->tasks->whereIn('status', ['blocked', 'rework', 'on_hold'])->take(10)->map(fn (Task $task) => [
            'id' => $task->id,
            'title' => $task->title,
            'status' => Task::STATUSES[$task->status] ?? $task->status,
            'assignee' => $task->assignee?->name ?? 'Unassigned',
            'reason' => $this->short($task->status === 'rework' ? $task->rework_notes : $task->escalation_reason),
            '_href' => '/tasks/'.$task->id,
        ])->values()->all();

        $milestones = $project->milestones->take(self::MAX_ROWS)->map(fn ($m) => [
            'id' => $m->id, 'title' => $m->title, 'status' => $m->status, 'due_date' => $m->due_date?->toDateString(),
        ])->values()->all();

        $deliverables = $project->deliverables->take(self::MAX_ROWS)->map(fn ($d) => [
            'id' => $d->id, 'title' => $d->title, 'status' => $d->status, 'due_date' => $d->due_date?->toDateString(),
        ])->values()->all();

        $updates = $project->updates()->limit(5)->get()->map(fn ($u) => [
            'date' => $u->created_at?->toDateString(), 'text' => $this->short($u->body, 200),
        ])->all();

        $blocks = [
            [
                'type' => 'record_card',
                'title' => $project->title,
                'href' => '/projects/'.$project->id,
                'fields' => [
                    ['label' => 'Client', 'value' => $client ?: 'Not set'],
                    ['label' => 'State', 'value' => $project->lifecycleLabel()],
                    ['label' => 'Due', 'value' => $project->due_date?->toDateString(), 'format' => 'date'],
                    ['label' => 'Deal value', 'value' => (float) $project->deal_value, 'format' => 'money'],
                    ['label' => 'Payment pending', 'value' => $project->paymentPending(), 'format' => 'money'],
                ],
            ],
            ['type' => 'progress', 'items' => [
                ['label' => "Work ({$project->completedTasksCount()} of {$project->totalTasksCount()} tasks)", 'percent' => $work],
                ['label' => 'Payment received', 'percent' => $paid],
            ]],
        ];

        if ($stuck !== []) {
            $blocks[] = self::table('Holding it up', [
                self::column('title', 'Task'), self::column('status', 'Status'),
                self::column('assignee', 'Assignee'), self::column('reason', 'Reason'),
            ], $stuck);
        }

        if ($milestones !== []) {
            $blocks[] = self::table('Milestones', [
                self::column('title', 'Milestone'), self::column('status', 'Status'), self::column('due_date', 'Due', 'date'),
            ], $milestones);
        }

        return new ToolResult([
            'title' => $project->title,
            'client' => $client,
            'state' => $project->lifecycleLabel(),
            'start_date' => $project->start_date?->toDateString(),
            'due_date' => $project->due_date?->toDateString(),
            'past_due' => $project->isOverdue(),
            'work_percent' => $work,
            'tasks_total' => $project->totalTasksCount(),
            'tasks_by_status' => $project->tasks->countBy('status')->all(),
            'deal_value' => (float) $project->deal_value,
            'payment_received' => $project->paymentBooked(),
            'payment_pending' => $project->paymentPending(),
            'payment_percent' => $paid,
            'team' => $project->members->pluck('name')->all(),
            'stuck_tasks' => array_map(fn (array $t) => collect($t)->except('_href')->all(), $stuck),
            'milestones' => $milestones,
            'deliverables' => $deliverables,
            'latest_updates' => $updates,
        ], $blocks, 1);
    }
}
