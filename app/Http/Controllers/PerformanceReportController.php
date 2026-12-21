<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\User;
use App\Services\ManagerPerformanceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PerformanceReportController extends Controller
{
    public function __construct(
        protected ManagerPerformanceService $performanceService
    ) {}

    /**
     * Display the Monthly Manager Performance Tracking Report.
     */
    public function index(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();

        // Access allowed only for Admin and Department Managers
        if (! $currentUser->isAdmin() && ! $currentUser->isManager()) {
            abort(403, 'Access denied. The performance report is reserved for management and administrators.');
        }

        $now = Carbon::now();
        $year = (int) $request->input('year', $now->year);
        $month = (int) $request->input('month', $now->month);

        if ($month < 1 || $month > 12) {
            $month = $now->month;
        }

        if ($year < 2020 || $year > 2035) {
            $year = $now->year;
        }

        $reportingManagers = $this->performanceService->getReportingManagers($currentUser);

        // Determine which manager to display
        $selectedManagerId = $request->input('manager_id');
        $selectedMemberId = $request->input('member_id');
        $isAllView = false;
        $selectedManager = null;
        $report = null;
        $allManagersSummary = [];
        $teamMembers = collect();

        if ($currentUser->isAdmin()) {
            if ($selectedMemberId && $selectedMemberId !== 'all' && ($selectedManagerId === 'all' || ! $selectedManagerId)) {
                $targetMember = User::where('is_active', true)->find((int) $selectedMemberId);
                if ($targetMember) {
                    $selectedManager = $reportingManagers->firstWhere('id', $targetMember->manager_id)
                        ?? $reportingManagers->firstWhere('id', $targetMember->id);
                    $selectedManagerId = $selectedManager?->id ?? 'all';
                    $teamMembers = $selectedManager
                        ? $this->performanceService->getTeamMembers($selectedManager)
                        : User::where('is_active', true)->orderBy('name')->get()->filter(fn (User $u) => ! $u->isAdmin())->values();
                    $report = $this->performanceService->getIndividualUserReport($targetMember, $year, $month, $selectedManager);
                }
            }

            if (! $report && ($selectedManagerId === 'all' || (! $selectedManagerId && $reportingManagers->count() > 1))) {
                $isAllView = true;
                $allManagersSummary = $this->performanceService->getAllManagersSummary($year, $month);
                $selectedManagerId = 'all';
                $teamMembers = User::where('is_active', true)
                    ->with('roles:id,name')
                    ->orderBy('name')
                    ->get()
                    ->filter(fn (User $u) => ! $u->isAdmin())
                    ->values();
            } elseif (! $report) {
                $targetId = $selectedManagerId ? (int) $selectedManagerId : $reportingManagers->first()?->id;
                $selectedManager = $reportingManagers->firstWhere('id', $targetId) ?? $reportingManagers->first();
                if ($selectedManager) {
                    $selectedManagerId = $selectedManager->id;
                    $teamMembers = $this->performanceService->getTeamMembers($selectedManager);
                    if ($selectedMemberId && $selectedMemberId !== 'all') {
                        $targetMember = $teamMembers->firstWhere('id', (int) $selectedMemberId);
                        if ($targetMember) {
                            $report = $this->performanceService->getIndividualUserReport($targetMember, $year, $month, $selectedManager);
                        }
                    }
                    if (! $report) {
                        $report = $this->performanceService->getMonthlyReport($selectedManager, $year, $month);
                    }
                }
            }
        } else {
            // Manager viewing their department and team
            $selectedManager = $currentUser;
            $selectedManagerId = $currentUser->id;
            $teamMembers = $this->performanceService->getTeamMembers($selectedManager);

            if ($selectedMemberId && $selectedMemberId !== 'all') {
                $targetMember = $teamMembers->firstWhere('id', (int) $selectedMemberId);
                if ($targetMember) {
                    $report = $this->performanceService->getIndividualUserReport($targetMember, $year, $month, $selectedManager);
                }
            }

            if (! $report) {
                $report = $this->performanceService->getMonthlyReport($selectedManager, $year, $month);
            }
        }

        $months = [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
            5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
            9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
        ];

        $years = range($now->year - 2, $now->year + 1);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'current_user' => [
                    'id' => $currentUser->id,
                    'name' => $currentUser->name,
                    'is_admin' => $currentUser->isAdmin(),
                    'is_manager' => $currentUser->isManager(),
                ],
                'filters' => [
                    'year' => $year,
                    'month' => $month,
                    'months' => $months,
                    'years' => $years,
                ],
                'reporting_managers' => $reportingManagers->map(fn (User $manager) => $this->userPayload($manager))->values(),
                'selected_manager_id' => $selectedManagerId,
                'selected_manager' => $selectedManager ? $this->userPayload($selectedManager) : null,
                'team_members' => $teamMembers->map(fn (User $member) => $this->userPayload($member))->values(),
                'selected_member_id' => $selectedMemberId,
                'is_all_view' => $isAllView,
                'all_managers_summary' => collect($allManagersSummary)->map(fn (array $row) => [
                    'manager' => $this->userPayload($row['manager']),
                    'department' => $row['department'],
                    'summary' => $row['summary'],
                    'has_data' => $row['has_data'],
                ])->values(),
                'report' => $report ? $this->reportPayload($report) : null,
            ]]);
        }

        return view('reports.performance.index', compact(
            'currentUser',
            'reportingManagers',
            'selectedManager',
            'selectedManagerId',
            'teamMembers',
            'selectedMemberId',
            'isAllView',
            'report',
            'allManagersSummary',
            'year',
            'month',
            'months',
            'years'
        ));
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'designation' => $user->designation,
            'department' => $user->department,
            'avatar_url' => $user->avatar_url,
        ];
    }

    private function reportPayload(array $report): array
    {
        return [
            'is_individual' => (bool) ($report['is_individual'] ?? false),
            'manager' => ($report['manager'] ?? null) ? $this->userPayload($report['manager']) : null,
            'user' => ($report['user'] ?? null) ? $this->userPayload($report['user']) : null,
            'period' => [
                'year' => $report['period']['year'],
                'month' => $report['period']['month'],
                'month_name' => $report['period']['month_name'],
                'is_current_month' => $report['period']['is_current_month'],
            ],
            'has_data' => $report['has_data'],
            'summary' => $report['summary'],
            'priorities' => $report['priorities'],
            'team_summary' => $report['team_summary'],
            'team_members_performance' => collect($report['team_members_performance'])->map(fn (array $row) => [
                'user' => $this->userPayload($row['user']),
                'is_manager' => $row['is_manager'],
                'summary' => $row['summary'],
                'has_data' => $row['has_data'],
            ])->values(),
            'tasks' => $report['tasks']->map(fn (Task $task) => [
                'id' => $task->id,
                'title' => $task->title,
                'project_title' => $task->project?->title ?? $task->project_name,
                'assignee_name' => $task->assignee?->name,
                'priority' => $task->priority,
                'status' => $task->status,
                'created_at' => $task->created_at?->toDateString(),
                'due_date' => $task->due_date?->toDateString(),
                'completed_at' => $task->completed_at?->toDateString(),
                'is_completed' => $task->isCompleted(),
                'is_overdue' => $task->isOverdue(),
                'is_delayed' => $task->due_date && $task->completed_at
                    && $task->completed_at->startOfDay()->gt($task->due_date->endOfDay()),
                'formatted_time_spent' => $task->formattedTimeSpent(),
            ])->values(),
        ];
    }
}

