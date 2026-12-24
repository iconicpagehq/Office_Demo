<?php

namespace App\Http\Controllers\AppApi\Staff;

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
        $query = Task::query()
            ->forUser($request->user()->id)
            ->with(['assignee', 'creator', 'project']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->query('priority'));
        }

        if ($request->filled('project_id')) {
            $query->where('project_id', $request->integer('project_id'));
        }

        if ($request->boolean('mine_only')) {
            $query->where('assigned_to', $request->user()->id);
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $tasks = $query->orderByRaw("CASE
            WHEN status = 'in_progress' THEN 1
            WHEN status = 'open' THEN 2
            WHEN status = 'in_review' THEN 3
            WHEN status = 'completed' THEN 4
            ELSE 5 END")
            ->orderBy('due_date')
            ->latest('id')
            ->paginate($this->perPage($request));

        return $this->paginated(
            $tasks,
            $tasks->getCollection()->map(fn (Task $task) => $this->taskPayload($task))->values()->all(),
            'Tasks loaded.'
        );
    }

    public function stats(Request $request)
    {
        $base = Task::query()->forUser($request->user()->id);

        return $this->sendResponse([
            'total' => (clone $base)->count(),
            'open' => (clone $base)->where('status', 'open')->count(),
            'in_progress' => (clone $base)->where('status', 'in_progress')->count(),
            'in_review' => (clone $base)->where('status', 'in_review')->count(),
            'completed' => (clone $base)->where('status', 'completed')->count(),
            'overdue' => (clone $base)->whereNotIn('status', ['completed', 'cancelled'])
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', today())
                ->count(),
        ], 'Task stats loaded.');
    }

    public function show(Request $request, Task $task)
    {
        $task = Task::query()
            ->forUser($request->user()->id)
            ->with(['assignee', 'creator', 'project', 'comments.user', 'subtasks'])
            ->findOrFail($task->id);

        return $this->sendResponse($this->taskPayload($task, true), 'Task loaded.');
    }

    public function update(Request $request, Task $task, TaskService $taskService)
    {
        $task = Task::query()->forUser($request->user()->id)->findOrFail($task->id);
        abort_unless($request->user()->can('update', $task), 403, 'You do not have permission to update this task.');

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

        return $this->sendResponse(
            $this->taskPayload($task->load(['assignee', 'creator', 'project'])),
            'Task updated.'
        );
    }

    public function updateStatus(Request $request, Task $task, TaskService $taskService)
    {
        $task = Task::query()->forUser($request->user()->id)->findOrFail($task->id);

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

        return $this->sendResponse(
            $this->taskPayload($task->load(['assignee', 'creator', 'project'])),
            'Task status updated.'
        );
    }

    public function addComment(Request $request, Task $task, TaskService $taskService)
    {
        $task = Task::query()->forUser($request->user()->id)->findOrFail($task->id);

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

        return $this->sendResponse([
            'id' => $comment->id,
            'comment' => $comment->comment,
            'user' => $this->userBrief($request->user()),
            'created_at' => $this->iso($comment->created_at),
        ], 'Comment added.', 201);
    }

    public function addSubtask(Request $request, Task $task)
    {
        $task = Task::query()->forUser($request->user()->id)->findOrFail($task->id);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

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
        $task = Task::query()->forUser($request->user()->id)->findOrFail($task->id);
        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'is_completed' => 'sometimes|boolean',
        ]);

        $user = $request->user();
        $isDeptHeadOrAdmin = $user->isAdmin() || $user->isManager();
        $isTaskOwner = $task->assigned_to !== null && (int) $task->assigned_to === (int) $user->id;
        $isSubtaskAssignee = ($subtask->assigned_to !== null && (int) $subtask->assigned_to === (int) $user->id) || $isTaskOwner;
        if (array_key_exists('is_completed', $validated) && ! $isDeptHeadOrAdmin && ! $isSubtaskAssignee) {
            abort(403, 'You can only mark sub-tasks assigned to you as complete.');
        }

        $subtask->update([
            'title' => $validated['title'] ?? $subtask->title,
            'is_completed' => array_key_exists('is_completed', $validated)
                ? (bool) $validated['is_completed']
                : ! $subtask->is_completed,
        ]);
        $task->syncProgressFromSubtasks();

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
        $task = Task::query()->forUser($request->user()->id)->findOrFail($task->id);
        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $subtask->delete();

        return $this->sendResponse([], 'Subtask deleted.');
    }
}
