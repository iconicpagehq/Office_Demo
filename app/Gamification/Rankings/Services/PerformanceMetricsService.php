<?php

namespace App\Gamification\Rankings\Services;

use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PerformanceMetricsService
{
    public function calculateMetricsForTasks(Collection $tasks, CarbonInterface $startDate, CarbonInterface $endDate): array
    {
        $now = now();
        $completedTasks = $tasks->filter(fn (Task $task) => $task->status === 'completed');
        $completedCount = $completedTasks->count();
        $inProgressCount = $tasks->where('status', 'in_progress')->count();
        $openCount = $tasks->where('status', 'open')->count();
        $onHoldCount = $tasks->where('status', 'on_hold')->count();
        $cancelledCount = $tasks->where('status', 'cancelled')->count();
        $trackableTasks = $tasks->reject(fn (Task $task) => in_array($task->status, ['cancelled', 'on_hold'], true));
        $trackableCount = $trackableTasks->count();

        $onTimeCompletedCount = 0;
        $delayedCompletedCount = 0;
        $totalTurnaroundHours = 0;

        foreach ($completedTasks as $task) {
            $isDelayed = $task->due_date && $task->completed_at
                && $task->completed_at->startOfDay()->gt($task->due_date->endOfDay());

            if ($isDelayed) {
                $delayedCompletedCount++;
            } else {
                $onTimeCompletedCount++;
            }

            if ($task->created_at && $task->completed_at) {
                $totalTurnaroundHours += max(0, $task->created_at->diffInHours($task->completed_at));
            }
        }

        $overdueTasksCount = $tasks->filter(function (Task $task) use ($endDate, $now) {
            if (in_array($task->status, ['completed', 'cancelled', 'on_hold'], true) || ! $task->due_date) {
                return false;
            }

            $targetDate = $endDate->isPast() ? $endDate : $now;

            return $task->due_date->startOfDay()->lt($targetDate->startOfDay());
        })->count();

        $completionRate = $trackableCount > 0
            ? round(($completedCount / $trackableCount) * 100, 1)
            : ($completedCount > 0 ? 100 : 0);
        $onTimeRate = $completedCount > 0
            ? round(($onTimeCompletedCount / $completedCount) * 100, 1)
            : ($trackableCount === 0 ? 100 : 0);
        $avgTurnaroundHours = $completedCount > 0 ? round($totalTurnaroundHours / $completedCount, 1) : 0;
        $effectiveSeconds = (int) $tasks->sum(fn (Task $task) => (int) $task->currentSecondsSpent());

        $priorities = [];
        foreach (array_keys(Task::PRIORITIES) as $priority) {
            $priorities[$priority] = [
                'total' => $tasks->where('priority', $priority)->count(),
                'completed' => $completedTasks->where('priority', $priority)->count(),
            ];
        }

        if ($trackableCount === 0) {
            $performanceScore = 100;
            $hasData = $completedCount > 0;
            $grade = $hasData ? 'A+' : 'N/A';
            $gradeLabel = match (true) {
                $hasData => 'Outstanding',
                $onHoldCount > 0 => 'Tasks On Hold (Paused)',
                default => 'No Active Tasks',
            };
            $gradeColor = match (true) {
                $hasData => 'emerald',
                $onHoldCount > 0 => 'amber',
                default => 'gray',
            };
        } else {
            $hasData = true;
            $completionComponent = ($completionRate / 100) * 50;
            $onTimeComponent = ($onTimeRate / 100) * 35;
            $overduePenalty = min(15, $overdueTasksCount * 5);
            $overdueComponent = max(0, 15 - $overduePenalty);
            $performanceScore = (int) round($completionComponent + $onTimeComponent + $overdueComponent);

            if ($performanceScore >= 90) {
                $grade = 'A+';
                $gradeLabel = 'Outstanding';
                $gradeColor = 'emerald';
            } elseif ($performanceScore >= 80) {
                $grade = 'A';
                $gradeLabel = 'Exceeds Expectations';
                $gradeColor = 'blue';
            } elseif ($performanceScore >= 70) {
                $grade = 'B';
                $gradeLabel = 'Meets Expectations';
                $gradeColor = 'indigo';
            } elseif ($performanceScore >= 55) {
                $grade = 'C';
                $gradeLabel = 'Needs Improvement';
                $gradeColor = 'amber';
            } else {
                $grade = 'D';
                $gradeLabel = 'Action Required';
                $gradeColor = 'rose';
            }
        }

        $trackedHours = intdiv($effectiveSeconds, 3600);
        $trackedMinutes = intdiv($effectiveSeconds % 3600, 60);

        return [
            'has_data' => $hasData,
            'summary' => [
                'total_tasks' => $tasks->count(),
                'trackable_tasks' => $trackableCount,
                'completed_tasks' => $completedCount,
                'in_progress_tasks' => $inProgressCount,
                'pending_tasks' => $openCount,
                'on_hold_tasks' => $onHoldCount,
                'cancelled_tasks' => $cancelledCount,
                'active_tasks' => $inProgressCount + $openCount,
                'on_time_completed' => $onTimeCompletedCount,
                'delayed_completed' => $delayedCompletedCount,
                'overdue_tasks' => $overdueTasksCount,
                'completion_rate' => $completionRate,
                'on_time_rate' => $onTimeRate,
                'avg_turnaround_days' => round($avgTurnaroundHours / 24, 1),
                'avg_turnaround_hours' => $avgTurnaroundHours,
                'formatted_time_spent' => sprintf('%dh %02dm', $trackedHours, $trackedMinutes),
                'total_seconds_spent' => $effectiveSeconds,
                'performance_score' => $performanceScore,
                'grade' => $grade,
                'grade_label' => $gradeLabel,
                'grade_color' => $gradeColor,
            ],
            'priorities' => $priorities,
        ];
    }

    public function tasksForUserQuery(User $user, CarbonInterface $startDate, CarbonInterface $endDate): Builder
    {
        return Task::query()
            ->with(['project', 'creator', 'workLogs', 'assignee', 'latestReviewAction'])
            ->where('assigned_to', $user->id)
            ->where(function (Builder $query) use ($startDate, $endDate) {
                $query->whereBetween('created_at', [$startDate, $endDate])
                    ->orWhereBetween('due_date', [$startDate->toDateString(), $endDate->toDateString()])
                    ->orWhereBetween('completed_at', [$startDate, $endDate])
                    ->orWhere(function (Builder $subQuery) use ($startDate, $endDate) {
                        $subQuery->where('created_at', '<=', $endDate)
                            ->where(function (Builder $inner) use ($startDate) {
                                $inner->whereNull('completed_at')
                                    ->orWhere('completed_at', '>=', $startDate);
                            });
                    });
            })
            ->latest('id');
    }

    public function tasksForUser(User $user, CarbonInterface $startDate, CarbonInterface $endDate): Collection
    {
        return $this->tasksForUserQuery($user, $startDate, $endDate)->get();
    }

    public function verifiedTasksQuery(User $user, ?CarbonInterface $startDate = null, ?CarbonInterface $endDate = null): Builder
    {
        $query = Task::query()
            ->with(['latestReviewAction'])
            ->where('assigned_to', $user->id)
            ->where('status', 'completed')
            ->whereNotNull('completed_at');

        $this->applyVerifiedConstraints($query);

        if ($startDate && $endDate) {
            $query->whereBetween('completed_at', [$startDate, $endDate]);
        }

        return $query->latest('completed_at')->latest('id');
    }

    public function verifiedTasks(User $user, ?CarbonInterface $startDate = null, ?CarbonInterface $endDate = null): Collection
    {
        return $this->verifiedTasksQuery($user, $startDate, $endDate)->get();
    }

    public function verifiedTaskMetrics(User $user, ?CarbonInterface $startDate = null, ?CarbonInterface $endDate = null): array
    {
        $tasks = $this->verifiedTasks($user, $startDate, $endDate);
        $onTime = $tasks->filter(fn (Task $task) => ! $task->due_date
            || $task->completed_at->startOfDay()->lte($task->due_date->endOfDay()))->count();
        $reviewed = $tasks->filter(fn (Task $task) => $task->review_required);
        $approved = $reviewed->filter(fn (Task $task) => $task->latestReviewAction?->action === 'approved')->count();
        $priorityCounts = [];

        foreach (array_keys(Task::PRIORITIES) as $priority) {
            $priorityCounts[$priority] = $tasks->where('priority', $priority)->count();
        }

        return [
            'verified_task_count' => $tasks->count(),
            'on_time_completed' => $onTime,
            'on_time_completion_rate' => $tasks->count() > 0 ? round(($onTime / $tasks->count()) * 100, 1) : 0,
            'quality_reviewed_count' => $reviewed->count(),
            'quality_approval_count' => $approved,
            'quality_approval_rate' => $reviewed->count() > 0 ? round(($approved / $reviewed->count()) * 100, 1) : 0,
            'priority_counts' => $priorityCounts,
            'task_ids' => $tasks->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    public function verifiedCollaborationTaskCount(User $user): int
    {
        $query = Task::query()
            ->whereHas('collaborators', fn (Builder $query) => $query->where('user_id', $user->id))
            ->where('status', 'completed')
            ->whereNotNull('completed_at');

        $this->applyVerifiedConstraints($query);

        return $query->count();
    }

    public function isVerifiedTask(Task $task): bool
    {
        if ($task->status !== 'completed' || ! $task->completed_at) {
            return false;
        }

        if (! $task->review_required) {
            return true;
        }

        $latest = $task->relationLoaded('latestReviewAction')
            ? $task->latestReviewAction
            : $task->reviewActions()->first();

        return $latest?->action === 'approved';
    }

    protected function applyVerifiedConstraints(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query->where('review_required', false)
                ->orWhereHas('reviewActions', function (Builder $reviewQuery) {
                    $reviewQuery->where('action', 'approved')
                        ->whereRaw(
                            'task_review_actions.id = (SELECT latest.id FROM task_review_actions AS latest WHERE latest.task_id = tasks.id ORDER BY latest.created_at DESC, latest.id DESC LIMIT 1)'
                        );
                });
        });
    }
}
