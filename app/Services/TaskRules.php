<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskSubtask;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The one place that says who may change what on a task. Web, mobile,
 * punch-out and the checklist all go through TaskService, which asks here.
 */
class TaskRules
{
    /** Status moves allowed by hand. "rework" is only reached through Request rework. */
    public const TRANSITIONS = [
        'open' => ['in_progress', 'blocked', 'on_hold', 'in_review', 'completed', 'cancelled'],
        'in_progress' => ['open', 'blocked', 'on_hold', 'in_review', 'completed', 'cancelled'],
        'rework' => ['open', 'in_progress', 'blocked', 'on_hold', 'in_review', 'completed', 'cancelled'],
        'blocked' => ['open', 'in_progress', 'on_hold', 'in_review', 'completed', 'cancelled'],
        'on_hold' => ['open', 'in_progress', 'blocked', 'in_review', 'completed', 'cancelled'],
        'in_review' => ['open', 'in_progress', 'blocked', 'on_hold', 'completed', 'cancelled'],
        'completed' => ['open', 'in_progress'],
        'cancelled' => ['open'],
    ];

    /** Fields the person doing the work may not change unless they also manage the task. */
    private const MANAGED_FIELDS = ['priority', 'due_date', 'review_required'];

    public static function normalizeStatus(string $status): string
    {
        return $status === 'pending' ? 'open' : $status;
    }

    /** Only admins and managers give work to other people; everyone else creates tasks for themselves. */
    public static function canAssignOthers(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    /** Admin, the task's creator, or the manager responsible for it. */
    public static function canManage(User $user, Task $task): bool
    {
        if ($user->isAdmin() || (int) $task->assigned_by === (int) $user->id) {
            return true;
        }

        if (! $user->isManager()) {
            return false;
        }

        if ($task->department && strtolower((string) $user->department) === strtolower((string) $task->department)) {
            return true;
        }

        return $task->assignee && (int) $task->assignee->manager_id === (int) $user->id;
    }

    /**
     * Who may tick or untick one checklist item: whoever may edit the task,
     * the person the item is given to, or that person's own department head,
     * even when the task itself belongs to another department.
     */
    public static function canTickSubtask(User $user, Task $task, TaskSubtask $subtask): bool
    {
        if ($user->can('update', $task) || (int) $subtask->assigned_to === (int) $user->id) {
            return true;
        }

        $person = $subtask->assigned_to ? $subtask->assignee()->first() : null;

        if (! $person || ! $user->isManager()) {
            return false;
        }

        return (int) $person->manager_id === (int) $user->id
            || ($person->department && strtolower((string) $person->department) === strtolower((string) $user->department));
    }

    /** Who may complete a task that requires review. */
    public static function canApprove(User $user, Task $task): bool
    {
        return Gate::forUser($user)->allows('decideReview', $task);
    }

    public static function assertStatusChange(Task $task, User $actor, string $newStatus): void
    {
        $old = self::normalizeStatus((string) $task->status);
        $new = self::normalizeStatus($newStatus);

        if ($old === $new) {
            return;
        }

        if ($new === 'rework') {
            self::fail('status', 'Use "Request rework" to send a task back.');
        }

        if (isset(self::TRANSITIONS[$old]) && ! in_array($new, self::TRANSITIONS[$old], true)) {
            $from = Task::STATUSES[$old] ?? $old;
            $to = Task::STATUSES[$new] ?? $new;
            self::fail('status', "A {$from} task cannot be moved to {$to}.");
        }

        if ($new === 'completed' && $task->review_required && ! self::canApprove($actor, $task)) {
            self::fail('status', 'This task needs review. Submit it for review instead.');
        }
    }

    public static function assertManagedFields(Task $task, User $actor, array $data): void
    {
        if (self::canManage($actor, $task)) {
            return;
        }

        foreach (self::MANAGED_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $changed = match ($field) {
                'priority' => $data[$field] !== null && $data[$field] !== $task->priority,
                'due_date' => ($data[$field] ? Carbon::parse($data[$field])->toDateString() : null) !== $task->due_date?->toDateString(),
                'review_required' => (bool) $data[$field] !== (bool) $task->review_required,
            };

            if ($changed) {
                self::fail($field, 'Only the task creator or a manager can change the '.str_replace('_', ' ', $field).'.');
            }
        }
    }

    public static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
