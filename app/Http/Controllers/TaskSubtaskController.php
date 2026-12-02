<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\TaskSubtask;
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
        ]);

        $subtask = $task->subtasks()->create([
            'title' => $validated['title'],
            'sort_order' => (int) $task->subtasks()->max('sort_order') + 1,
        ]);

        $task->syncProgressFromSubtasks();

        return response()->json([
            'success' => true,
            'message' => 'Subtask added.',
            'data' => [
                'subtask' => $this->subtaskPayload($subtask),
                'task' => $this->taskState($task->fresh()),
            ],
        ], 201);
    }

    public function update(Request $request, Task $task, TaskSubtask $subtask)
    {
        $this->authorize('update', $task);

        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'is_completed' => ['sometimes', 'boolean'],
        ]);

        $subtask->fill($validated)->save();
        $task->syncProgressFromSubtasks();

        return response()->json([
            'success' => true,
            'message' => $subtask->is_completed ? 'Subtask completed.' : 'Subtask updated.',
            'data' => [
                'subtask' => $this->subtaskPayload($subtask),
                'task' => $this->taskState($task->fresh()),
            ],
        ]);
    }

    public function destroy(Request $request, Task $task, TaskSubtask $subtask)
    {
        $this->authorize('update', $task);

        abort_unless((int) $subtask->task_id === (int) $task->id, 404);

        $subtask->delete();
        $task->syncProgressFromSubtasks();

        return response()->json([
            'success' => true,
            'message' => 'Subtask removed.',
            'data' => ['task' => $this->taskState($task->fresh())],
        ]);
    }

    private function subtaskPayload(TaskSubtask $subtask): array
    {
        return [
            'id' => $subtask->id,
            'task_id' => $subtask->task_id,
            'title' => $subtask->title,
            'is_completed' => (bool) $subtask->is_completed,
            'sort_order' => (int) $subtask->sort_order,
        ];
    }

    private function taskState(Task $task): array
    {
        $subtasks = $task->subtasks;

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