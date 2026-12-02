<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Task;
use App\Models\TaskWorkLog;
use App\Models\User;
use App\Rbac\Rbac;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class ManagerPerformanceService
{
    /**
     * Get managers available for reporting.
     * Admin gets all active managers. A manager only gets themselves.
     */
    public function getReportingManagers(User $currentUser): Collection
    {
        if ($currentUser->isAdmin()) {
            return User::active()
                ->where(function ($q) {
                    $q->whereHas('roles', function ($rq) {
                        $rq->where('name', Rbac::MANAGER_ROLE)
                            ->orWhere('name', 'like', '%_manager');
                    })
                    ->orWhere('role', 'manager')
                    ->orWhere('role', 'like', '%_manager')
                    ->orWhere('designation', 'like', '%manager%');
                })
                ->orWhereIn('id', Department::whereNotNull('manager_id')->pluck('manager_id'))
                ->orderBy('name')
                ->get()
                ->filter(fn ($u) => ! $u->isAdmin())
                ->values();
        }

        return collect([$currentUser]);
    }

    /**
     * Get team members under this manager (including subordinates and members in the same department).
     */
    public function getTeamMembers(User $manager): Collection
    {
        return User::active()
            ->where(function ($q) use ($manager) {
                $q->where('manager_id', $manager->id)
                    ->orWhere('id', $manager->id);
                if ($manager->department) {
                    $q->orWhere('department', $manager->department);
                }
            })
            ->orderBy('name')
            ->get();
    }

    /**
     * Calculate standardized performance metrics from a collection of tasks.
     */
    public function calculateMetricsForTasks(Collection $tasks, Carbon $startDate, Carbon $endDate): array
    {
        return app(\App\Gamification\Rankings\Services\PerformanceMetricsService::class)
            ->calculateMetricsForTasks($tasks, $startDate, $endDate);
    }

    /**
     * Generate individual performance report for a specific employee/team member.
     */
    public function getIndividualUserReport(User $member, int $year, int $month, ?User $manager = null): array
    {
        $startDate = Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        $tasks = Task::with(['project', 'creator', 'workLogs', 'assignee'])
            ->where('assigned_to', $member->id)
            ->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('created_at', [$startDate, $endDate])
                    ->orWhereBetween('due_date', [$startDate->toDateString(), $endDate->toDateString()])
                    ->orWhereBetween('completed_at', [$startDate, $endDate])
                    ->orWhere(function ($sub) use ($startDate, $endDate) {
                        $sub->where('created_at', '<=', $endDate)
                            ->where(function ($inner) use ($startDate) {
                                $inner->whereNull('completed_at')
                                    ->orWhere('completed_at', '>=', $startDate);
                            });
                    });
            })
            ->latest('id')
            ->get();

        $metrics = $this->calculateMetricsForTasks($tasks, $startDate, $endDate);

        return [
            'user' => $member,
            'manager' => $manager ?? $member->departmentManager() ?? $member,
            'is_individual' => true,
            'period' => [
                'year' => $year,
                'month' => $month,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'month_name' => $startDate->format('F Y'),
                'is_current_month' => $startDate->isCurrentMonth(),
            ],
            'has_data' => $metrics['has_data'],
            'summary' => $metrics['summary'],
            'priorities' => $metrics['priorities'],
            'tasks' => $tasks,
            'team_summary' => null,
            'team_members_performance' => [],
        ];
    }

    /**
     * Get individual performance summaries for all team members under a manager.
     */
    public function getTeamMembersPerformance(User $manager, int $year, int $month): array
    {
        $teamMembers = $this->getTeamMembers($manager);
        $membersSummary = [];

        foreach ($teamMembers as $member) {
            $indReport = $this->getIndividualUserReport($member, $year, $month, $manager);
            $membersSummary[] = [
                'user' => $member,
                'is_manager' => (int) $member->id === (int) $manager->id,
                'summary' => $indReport['summary'],
                'has_data' => $indReport['has_data'],
            ];
        }

        // Sort: Members with highest performance score and completed tasks first
        usort($membersSummary, function ($a, $b) {
            if ($a['summary']['performance_score'] === $b['summary']['performance_score']) {
                return $b['summary']['completed_tasks'] <=> $a['summary']['completed_tasks'];
            }
            return $b['summary']['performance_score'] <=> $a['summary']['performance_score'];
        });

        return $membersSummary;
    }

    /**
     * Generate monthly performance metrics for a specific manager (and their department/team).
     */
    public function getMonthlyReport(User $manager, int $year, int $month): array
    {
        $startDate = Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        // Resolve team members under this manager (including the manager themselves)
        $teamMemberIds = $this->getTeamMembers($manager)->pluck('id')->all();

        // Tasks assigned to this manager, their team members, assigned by manager, or in their department
        $tasks = Task::with(['project', 'creator', 'workLogs', 'assignee'])
            ->where(function ($q) use ($manager, $teamMemberIds) {
                $q->whereIn('assigned_to', $teamMemberIds)
                    ->orWhere('assigned_by', $manager->id);
                if ($manager->department) {
                    $q->orWhere('department', $manager->department);
                }
            })
            ->where(function ($q) use ($startDate, $endDate) {
                // 1. Created/assigned during this month
                $q->whereBetween('created_at', [$startDate, $endDate])
                    // 2. Due during this month
                    ->orWhereBetween('due_date', [$startDate->toDateString(), $endDate->toDateString()])
                    // 3. Completed during this month
                    ->orWhereBetween('completed_at', [$startDate, $endDate])
                    // 4. In progress or pending during this month
                    ->orWhere(function ($sub) use ($startDate, $endDate) {
                        $sub->where('created_at', '<=', $endDate)
                            ->where(function ($inner) use ($startDate) {
                                $inner->whereNull('completed_at')
                                    ->orWhere('completed_at', '>=', $startDate);
                            });
                    });
            })
            ->latest('id')
            ->get();

        $metrics = $this->calculateMetricsForTasks($tasks, $startDate, $endDate);
        $teamMembersPerformance = $this->getTeamMembersPerformance($manager, $year, $month);

        // Team / Department aggregate metrics
        $teamSummary = null;
        if ($manager->department) {
            $teamMembers = User::active()->where('department', $manager->department)->get();
            $deptMemberIds = $teamMembers->pluck('id')->all();

            $teamTasks = Task::whereIn('assigned_to', $deptMemberIds)
                ->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('created_at', [$startDate, $endDate])
                        ->orWhereBetween('due_date', [$startDate->toDateString(), $endDate->toDateString()])
                        ->orWhereBetween('completed_at', [$startDate, $endDate]);
                })
                ->get();

            $trackableTeamTasks = $teamTasks->reject(fn ($t) => in_array($t->status, ['cancelled', 'on_hold'], true));
            $teamTotal = $trackableTeamTasks->count();
            $teamCompleted = $teamTasks->where('status', 'completed')->count();
            $teamRate = $teamTotal > 0 ? round(($teamCompleted / $teamTotal) * 100, 1) : ($teamCompleted > 0 ? 100 : 0);

            $teamSummary = [
                'department' => ucfirst($manager->department),
                'member_count' => count($deptMemberIds),
                'total_tasks' => $teamTotal,
                'completed_tasks' => $teamCompleted,
                'on_hold_tasks' => $teamTasks->where('status', 'on_hold')->count(),
                'completion_rate' => $teamRate,
            ];
        }

        return [
            'manager' => $manager,
            'is_individual' => false,
            'period' => [
                'year' => $year,
                'month' => $month,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'month_name' => $startDate->format('F Y'),
                'is_current_month' => $startDate->isCurrentMonth(),
            ],
            'has_data' => $metrics['has_data'],
            'summary' => $metrics['summary'],
            'priorities' => $metrics['priorities'],
            'tasks' => $tasks,
            'team_summary' => $teamSummary,
            'team_members_performance' => $teamMembersPerformance,
        ];
    }

    /**
     * Get summary metrics for all managers for a specific month (for executive comparison view).
     */
    public function getAllManagersSummary(int $year, int $month): array
    {
        $managers = User::active()
            ->where(function ($q) {
                $q->whereHas('roles', function ($rq) {
                    $rq->where('name', Rbac::MANAGER_ROLE)
                        ->orWhere('name', 'like', '%_manager');
                })
                ->orWhere('role', 'manager')
                ->orWhere('role', 'like', '%_manager')
                ->orWhere('designation', 'like', '%manager%');
            })
            ->orWhereIn('id', Department::whereNotNull('manager_id')->pluck('manager_id'))
            ->orderBy('name')
            ->get()
            ->filter(fn ($u) => ! $u->isAdmin())
            ->values();

        $summaries = [];
        foreach ($managers as $manager) {
            $report = $this->getMonthlyReport($manager, $year, $month);
            $summaries[] = [
                'manager' => $manager,
                'department' => $manager->department ? ucfirst($manager->department) : 'General',
                'summary' => $report['summary'],
                'has_data' => $report['has_data'],
            ];
        }

        return $summaries;
    }
}

