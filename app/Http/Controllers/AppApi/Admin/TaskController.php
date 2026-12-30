<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Task;
use App\Models\TaskSubtask;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaskController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request)
    {
        $query = Task::with(['assignee', 'creator', 'project']);

        $tab = (string) $request->query('tab', 'all');
        if ($tab === 'my') {
            $query->where('assigned_to', $request->user()->id);
        } elseif ($tab === 'created') {
            $query->where('assigned_by', $request->user()->id);
        } elseif ($tab === 'overdue') {
            $query->overdue();
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->query('priority'));
        }

        if ($request->filled('project_id')) {
            $query->where('project_id', $request->integer('project_id'));
        }

        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->integer('assigned_to'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('project_name', 'like', "%{$search}%");
            });
        }

        $sort = $request->query('sort', 'newest');
        $query = match ($sort) {
            'due_date' => $query->orderByRaw('due_date IS NULL')->orderBy('due_date'),
            'priority' => $query->orderByRaw("CASE priority WHEN 'urgent' THEN 1 WHEN 'critical' THEN 2 WHEN 'high' THEN 3 WHEN 'medium' THEN 4 ELSE 5 END"),
            default => $query->latest(),
        };

        $tasks = $query->paginate($this->perPage($request));

        return $this->paginated(
            $tasks,
            $tasks->getCollection()->map(fn (Task $task) => $this->taskPayload($task))->values()->all(),
            'Tasks loaded.'
        );
    }

    public function stats(Request $request)
    {
        $base = Task::query();

        return $this->sendResponse([
            'total' => (clone $base)->count(),
            'by_status' => collect(Task::STATUSES)->keys()->mapWithKeys(
                fn ($status) => [$status => (clone $base)->where('status', $status)->count()]
            ),
            'overdue' => (clone $base)->overdue()->count(),
            'completed_today' => (clone $base)->where('status', 'completed')->whereDate('completed_at', today())->count(),
        ], 'Task statistics loaded.');
    }

    public function show(Request $request, Task $task)
    {
        $task->load([
            'assignee',
            'creator',
            'project',
            'comments.user',
            'comments.replies.user',
            'attachments.user',
            'collaboratorUsers',
            'subtasks',
        ]);

        return $this->sendResponse($this->taskPayload($task, true), 'Task loaded.');
    }

    public function store(Request $request, TaskService $taskService)
    {
        abort_unless($request->user()->can('create', Task::class), 403, 'You do not have permission to create tasks.');

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'expected_outcomes' => 'nullable|string',
            'priority' => ['sometimes', 'required', Rule::in(array_keys(Task::PRIORITIES))],
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:start_date',
            'project_id' => 'nullable|exists:projects,id',
            'review_required' => 'nullable|boolean',
            'assigned_to' => 'nullable|exists:users,id',
            'assignment_notes' => 'nullable|string|max:1000',
            'department' => 'nullable|string|max:60',
        ]);

        $task = $taskService->createTask($request->user(), $validated);

        return $this->sendResponse($this->taskPayload($task->load(['assignee', 'creator', 'project'])), 'Task created.', 201);
    }

    public function update(Request $request, Task $task, TaskService $taskService)
    {
        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'expected_outcomes' => 'nullable|string',
            'priority' => ['sometimes', 'required', Rule::in(array_keys(Task::PRIORITIES))],
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'progress' => 'nullable|integer|min:0|max:100',
            'project_id' => 'nullable|exists:projects,id',
            'review_required' => 'nullable|boolean',
            'assigned_to' => 'nullable|exists:users,id',
            'department' => 'nullable|string|max:60',
            'status' => ['nullable', Rule::in(array_keys(Task::STATUSES))],
        ]);

        $task = $taskService->updateTask($task, $request->user(), $validated);

        return $this->sendResponse($this->taskPayload($task->load(['assignee', 'creator', 'project'])), 'Task updated.');
    }

    public function updateStatus(Request $request, Task $task, TaskService $taskService)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(Task::STATUSES))],
            'progress' => 'nullable|integer|min:0|max:100',
            'comment' => 'nullable|string|max:1000',
        ]);

        $task = $taskService->updateStatus(
            $task,
            $request->user(),
            $validated['status'],
            $validated['progress'] ?? null,
            $validated['comment'] ?? null
        );

        return $this->sendResponse($this->taskPayload($task), 'Task status updated.');
    }

    public function addComment(Request $request, Task $task, TaskService $taskService)
    {
        $validated = $request->validate([
            'comment' => 'required|string|max:5000',
            'parent_id' => 'nullable|exists:task_comments,id',
        ]);

        $comment = $taskService->addComment(
            $task,
            $request->user(),
            $validated['comment'],
            $validated['parent_id'] ?? null
        );

        return $this->sendResponse($this->taskCommentPayload($comment->load('user')), 'Comment added.', 201);
    }

    public function destroy(Request $request, Task $task)
    {
        $task->delete();

        return $this->sendResponse([], 'Task deleted.');
    }

    public function addSubtask(Request $request, Task $task)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        if (! empty($validated['assigned_to'])) {
            app(TaskService::class)->assertCanAssignTo($request->user(), \App\Models\User::findOrFail((int) $validated['assigned_to']));
        }

        $nextOrder = ((int) $task->subtasks()->max('sort_order')) + 1;
        $attrs = [
            'title' => $validated['title'],
            'is_completed' => false,
            'sort_order' => $nextOrder,
        ];
        $defaultAssignee = ! empty($validated['assigned_to']) ? (int) $validated['assigned_to'] : ($task->assigned_to ? (int) $task->assigned_to : null);
        if ($defaultAssignee !== null) {
            $attrs['assigned_to'] = $defaultAssignee;
        }
        $subtask = $task->subtasks()->create($attrs);
        app(TaskService::class)->syncChecklist($task, $request->user());

        return $this->sendResponse([
            'id' => $subtask->id,
            'title' => $subtask->title,
            'is_completed' => (bool) $subtask->is_completed,
            'assigned_to' => $subtask->assigned_to,
            'sort_order' => (int) $subtask->sort_order,
        ], 'Subtask added.', 201);
    }

    public function updateSubtask(Request $request, Task $task, TaskSubtask $subtask)
    {
        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'is_completed' => 'sometimes|boolean',
        ]);

        $subtask->update([
            'title' => $validated['title'] ?? $subtask->title,
            // An empty request flips the tick; a rename leaves it alone
            'is_completed' => array_key_exists('is_completed', $validated)
                ? (bool) $validated['is_completed']
                : (isset($validated['title']) ? $subtask->is_completed : ! $subtask->is_completed),
        ]);

        if ($subtask->wasChanged('is_completed')) {
            app(TaskService::class)->syncChecklist($task, $request->user());
        }

        return $this->sendResponse([
            'id' => $subtask->id,
            'title' => $subtask->title,
            'is_completed' => (bool) $subtask->is_completed,
            'assigned_to' => $subtask->assigned_to,
            'sort_order' => (int) $subtask->sort_order,
        ], 'Subtask updated.');
    }

    public function deleteSubtask(Request $request, Task $task, TaskSubtask $subtask)
    {
        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $subtask->delete();
        app(TaskService::class)->syncChecklist($task, $request->user());

        return $this->sendResponse([], 'Subtask deleted.');
    }
}