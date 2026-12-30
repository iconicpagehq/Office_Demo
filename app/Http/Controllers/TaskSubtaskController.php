<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\TaskSubtask;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Http\Request;

/**
 * Checklist items that live under a task on the Projects board.
 */
class TaskSubtaskController extends Controller
{
    public function store(Request $request, Task $task)
    {
        $this->authorize('update', $task);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'assigned_to' => ['nullable', 'exists:users,id'],
        ]);

        if (! empty($validated['assigned_to'])) {
            app(TaskService::class)->assertCanAssignTo(
                $request->user(),
                User::findOrFail((int) $validated['assigned_to']),
                'assigned_to'
            );
        }

        $assignedTo = ! empty($validated['assigned_to'])
            ? (int) $validated['assigned_to']
            : ($task->assigned_to ? (int) $task->assigned_to : null);

        $subtask = $task->subtasks()->create([
            'title' => $validated['title'],
            'assigned_to' => $assignedTo,
            'sort_order' => (int) $task->subtasks()->max('sort_order') + 1,
        ]);

        app(TaskService::class)->syncChecklist($task, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Subtask added.',
            'data' => [
                'subtask' => $this->subtaskPayload($subtask->load('assignee:id,name,avatar')),
                'task' => $this->taskState($task->fresh(['subtasks.assignee:id,name,avatar'])),
            ],
        ], 201);
    }

    public function update(Request $request, Task $task, TaskSubtask $subtask)
    {
        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $user = $request->user();
        $canManageTask = $user->can('update', $task);
        $isTaskOwner = $task->assigned_to !== null && (int) $task->assigned_to === (int) $user->id;
        $isSubtaskAssignee = ($subtask->assigned_to !== null && (int) $subtask->assigned_to === (int) $user->id) || $isTaskOwner;

        // A department head may tick their own team's items on another department's task
        $mayTick = $isSubtaskAssignee || \App\Services\TaskRules::canTickSubtask($user, $task, $subtask);

        if (! $canManageTask && ! $mayTick) {
            abort(403, 'You do not have permission to update this sub-task.');
        }

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'is_completed' => ['sometimes', 'boolean'],
            'assigned_to' => ['sometimes', 'nullable', 'exists:users,id'],
        ]);

        if (array_key_exists('is_completed', $validated) && ! $canManageTask && ! $mayTick) {
            abort(403, 'You can only mark sub-tasks assigned to you as complete.');
        }

        if (! $canManageTask) {
            // Sub-task assignees who cannot edit the whole parent task may still toggle completion
            $validated = array_intersect_key($validated, ['is_completed' => true]);
        } elseif (array_key_exists('assigned_to', $validated)) {
            $validated['assigned_to'] = ! empty($validated['assigned_to'])
                ? (int) $validated['assigned_to']
                : ($task->assigned_to ? (int) $task->assigned_to : null);
            if ($validated['assigned_to'] !== null) {
                app(TaskService::class)->assertCanAssignTo(
                    $user,
                    User::findOrFail($validated['assigned_to']),
                    'assigned_to'
                );
            }
        }

        $subtask->fill($validated)->save();
        if ($subtask->wasChanged('is_completed')) {
            app(TaskService::class)->syncChecklist($task, $request->user());
        }

        return response()->json([
            'success' => true,
            'message' => $subtask->is_completed ? 'Subtask completed.' : 'Subtask updated.',
            'data' => [
                'subtask' => $this->subtaskPayload($subtask->fresh('assignee:id,name,avatar')),
                'task' => $this->taskState($task->fresh(['subtasks.assignee:id,name,avatar'])),
            ],
        ]);
    }

    public function destroy(Request $request, Task $task, TaskSubtask $subtask)
    {
        $this->authorize('update', $task);

        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $subtask->delete();
        app(TaskService::class)->syncChecklist($task, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Subtask removed.',
            'data' => ['task' => $this->taskState($task->fresh(['subtasks.assignee:id,name,avatar']))],
        ]);
    }

    private function subtaskPayload(TaskSubtask $subtask): array
    {
        $assignee = $subtask->relationLoaded('assignee') ? $subtask->assignee : $subtask->assignee()->first(['id', 'name', 'avatar']);
        $user = request()->user();
        $canToggle = $user && \App\Services\TaskRules::canTickSubtask($user, $subtask->task, $subtask);

        return [
            'id' => $subtask->id,
            'task_id' => $subtask->task_id,
            'title' => $subtask->title,
            'assigned_to' => $subtask->assigned_to ? (int) $subtask->assigned_to : null,
            'assignee' => $assignee ? [
                'id' => $assignee->id,
                'name' => $assignee->name,
                'avatar_url' => $assignee->avatar_url,
            ] : null,
            'is_completed' => (bool) $subtask->is_completed,
            'can_toggle' => (bool) $canToggle,
            'sort_order' => (int) $subtask->sort_order,
        ];
    }

    private function taskState(Task $task): array
    {
        $subtasks = $task->subtasks()->with('assignee:id,name,avatar')->orderBy('sort_order')->orderBy('id')->get();

        return [
            'id' => $task->id,
            'status' => $task->status,
            'progress' => (int) $task->progress,
            'subtasks' => $subtasks->map(fn (TaskSubtask $subtask) => $this->subtaskPayload($subtask))->values(),
            'subtasks_total' => $subtasks->count(),
            'subtasks_completed' => $subtasks->where('is_completed', true)->count(),
        ];
    }
}