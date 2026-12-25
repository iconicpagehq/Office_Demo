<?php

namespace App\Services\Assistant\Tools;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use App\Services\TaskService;
use Illuminate\Validation\Rule;

class CreateTask extends Tool
{
    public function name(): string
    {
        return 'create_task';
    }

    protected function description(): string
    {
        return 'Create a new task and assign it to an employee and/or link it to a project. Use find_records first to resolve employee_id and project_id.';
    }

    protected function properties(): array
    {
        return [
            'title' => ['type' => 'string', 'description' => 'Task title'],
            'assigned_to' => ['type' => 'integer', 'description' => 'Employee user ID to assign the task to'],
            'project_id' => ['type' => 'integer', 'description' => 'Project ID to link the task to'],
            'priority' => ['type' => 'string', 'enum' => array_keys(Task::PRIORITIES)],
            'due_date' => ['type' => 'string', 'description' => 'Due date in YYYY-MM-DD format'],
            'description' => ['type' => 'string', 'description' => 'Optional task description'],
        ];
    }

    protected function required(): array
    {
        return ['title'];
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'priority' => ['nullable', Rule::in(array_keys(Task::PRIORITIES))],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function run(array $args, User $user): ToolResult
    {
        $project = ! empty($args['project_id']) ? Project::find($args['project_id']) : null;

        $task = app(TaskService::class)->createTask($user, [
            'title' => trim((string) $args['title']),
            'assigned_to' => $args['assigned_to'] ?? null,
            'project_id' => $project?->id,
            'project_name' => $project?->title,
            'priority' => $args['priority'] ?? 'medium',
            'due_date' => $args['due_date'] ?? null,
            'description' => $args['description'] ?? null,
        ])->load(['assignee:id,name', 'project:id,title']);

        return new ToolResult([
            'created' => true,
            'task' => [
                'id' => $task->id,
                'title' => $task->title,
                'status' => $task->status,
                'priority' => $task->priority,
                'assigned_to' => $task->assignee?->name,
                'project' => $task->project?->title ?? $task->project_name,
                'due_date' => $task->due_date?->toDateString(),
            ],
        ], [], 1);
    }
}
