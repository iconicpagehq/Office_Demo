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

    public function index(Request $request, TaskService $taskService)
    {
        $user = $request->user();
        $view = (string) ($request->query('view', $request->query('tab', 'my_tasks')));

        if ($request->boolean('mine_only')) {
            $view = 'my_tasks';
        }

        $query = Task::query()
            ->with(['assignee', 'creator', 'project']);

        $applyMyScope = function ($q) use ($user) {
            $q->where(function ($sq) use ($user) {
                $sq->where('assigned_to', $user->id)
                    ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
            });
        };

        $applyTeamScope = function ($q) use ($user, $taskService) {
            if ($user->isAdmin()) {
                return;
            }

            $teamMemberIds = $taskService->eligibleDelegates($user)
                ->pluck('id')
                ->push($user->id)
                ->unique()
                ->all();
            $userDept = strtolower(trim((string) $user->department));

            $q->where(function ($sq) use ($teamMemberIds, $user, $userDept) {
                $sq->whereIn('assigned_to', $teamMemberIds)
                    ->orWhere('assigned_by', $user->id)
                    ->orWhereHas('subtasks', fn ($sub) => $sub->whereIn('assigned_to', $teamMemberIds));

                if ($userDept !== '') {
                    $sq->orWhereRaw('LOWER(department) = ?', [$userDept]);
                }
            });
        };

        $isManager = $user->isAdmin() || $user->isManager() || $user->can('tasks.create') || $user->subordinates()->exists();

        match ($view) {
            'created_by_me', 'created' => $query->where('assigned_by', $user->id),
            'team_tasks', 'team' => $applyTeamScope($query),
            'overdue' => (function () use ($query, $isManager, $applyTeamScope, $applyMyScope) {
                $query->overdue();
                if ($isManager) {
                    $applyTeamScope($query);
                } else {
                    $applyMyScope($query);
                }
            })(),
            default => $applyMyScope($query),
        };

        if (! $user->isAdmin() && ! $user->isManager()) {
            $query->where(function ($q) use ($user) {
                $q->where('assigned_to', $user->id)
                    ->orWhereDoesntHave('activityLogs', fn ($log) => $log->where('user_id', $user->id)->where('action', 'delegated'));
            });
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

    public function delegates(Request $request, TaskService $taskService)
    {
        $task = $request->filled('task_id') ? Task::find($request->integer('task_id')) : null;
        $candidates = $taskService->eligibleDelegates($request->user(), $task);
        if (! \App\Services\TaskRules::canAssignOthers($request->user())) {
            $candidates = $candidates->where('id', $request->user()->id);
        }

        if ($request->filled('search')) {
            $needle = strtolower(trim((string) $request->query('search')));
            $candidates = $candidates->filter(function ($u) use ($needle) {
                return str_contains(strtolower((string) $u->name), $needle)
                    || str_contains(strtolower((string) $u->email), $needle);
            });
        }

        return $this->sendResponse(
            $candidates->map(fn ($u) => $this->userBrief($u))->values()->all(),
            'Eligible delegates loaded.'
        );
    }

    public function show(Request $request, Task $task)
    {
        $task->load(['assignee', 'creator', 'project', 'comments.user', 'subtasks']);
        abort_unless($request->user()->can('view', $task), 403, 'You do not have permission to view this task.');

        return $this->sendResponse($this->taskPayload($task, true), 'Task loaded.');
    }

    public function update(Request $request, Task $task, TaskService $taskService)
    {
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

    public function delegate(Request $request, Task $task, TaskService $taskService)
    {
        abort_unless($request->user()->can('delegate', $task), 403, 'You do not have permission to delegate this task.');

        $validated = $request->validate([
            'assigned_to' => 'required|exists:users,id',
            'notes' => 'nullable|string|max:1000',
        ]);

        $task = $taskService->delegateTask(
            $task,
            $request->user(),
            (int) $validated['assigned_to'],
            $validated['notes'] ?? null
        );

        return $this->sendResponse(
            $this->taskPayload($task->load(['assignee', 'creator', 'project'])),
            'Task delegated.'
        );
    }

    public function addComment(Request $request, Task $task, TaskService $taskService)
    {
        abort_unless($request->user()->can('comment', $task), 403, 'You do not have permission to comment on this task.');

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

        // Same rule as the web: whoever may edit the task (its department head
        // included), the task owner, or the person the sub-task is given to.
        $user = $request->user();
        $canManageTask = $user->can('update', $task);
        $isSubtaskAssignee = $subtask->assigned_to !== null && (int) $subtask->assigned_to === (int) $user->id;
        abort_unless($isSubtaskAssignee || \App\Services\TaskRules::canTickSubtask($user, $task, $subtask), 403, 'You can only mark sub-tasks assigned to you as complete.');

        // Only someone who may edit the task can rename; a refused rename must not flip the tick
        abort_if(! $canManageTask && isset($validated['title']), 403, 'Only the task owner or department head can rename a sub-task.');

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
        $task = Task::query()->forUser($request->user()->id)->findOrFail($task->id);
        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $subtask->delete();
        app(TaskService::class)->syncChecklist($task, $request->user());

        return $this->sendResponse([], 'Subtask deleted.');
    }
}
