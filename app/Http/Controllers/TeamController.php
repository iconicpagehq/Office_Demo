<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TeamController extends Controller
{
    /**
     * Display team members under the current manager.
     */
    public function index(Request $request)
    {
        abort_unless(Gate::allows('team.view'), 403);

        $currentUser = $request->user();
        $today = Carbon::today();
        $startOfMonth = Carbon::today()->startOfMonth();
        $endOfMonth = Carbon::today()->endOfMonth();

        // 1. Build team query
        $query = User::query()
            ->where('is_active', true)
            ->with(['roles']);

        if (! $currentUser->isAdmin()) {
            $query->where(function ($q) use ($currentUser) {
                $q->where('manager_id', $currentUser->id);
                if ($currentUser->department) {
                    $q->orWhere(function ($sub) use ($currentUser) {
                        $sub->where('department', $currentUser->department)
                            ->where('id', '!=', $currentUser->id);
                    });
                }
            });
        } else {
            // Admins are employers/bosses, not subordinate team members
            $query->whereDoesntHave('roles', fn ($q) => $q->where('name', \App\Rbac\Rbac::ADMIN_ROLE));
        }

        // Apply search
        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('emp_id', 'like', "%{$search}%");
            });
        }

        // Apply designation filter
        if ($designation = $request->string('designation')->trim()->value()) {
            $query->where('designation', $designation);
        }

        $allTeamMembers = $query->orderBy('name')->get();

        // Fetch today's attendances for these members
        $memberIds = $allTeamMembers->pluck('id')->all();

        $todayAttendances = Attendance::whereIn('user_id', $memberIds)
            ->whereDate('date', $today)
            ->get()
            ->keyBy('user_id');

        // Fetch active leaves for today
        $todayLeaves = LeaveRequest::whereIn('user_id', $memberIds)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->with('leaveType')
            ->get()
            ->keyBy('user_id');

        // Pending leave requests count for the team
        $pendingLeaves = LeaveRequest::whereIn('user_id', $memberIds)
            ->where('status', 'pending')
            ->with(['user', 'leaveType'])
            ->latest()
            ->get();

        // Monthly attendance aggregations
        $monthlyAttendances = Attendance::whereIn('user_id', $memberIds)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->get()
            ->groupBy('user_id');

        // Daily tasks completed today by team members (vanishes tomorrow)
        $todayCompletedTasks = \App\Models\Task::whereIn('assigned_to', $memberIds)
            ->where('status', 'completed')
            ->whereDate('completed_at', $today)
            ->get()
            ->groupBy('assigned_to');

        $todayTeamTasksCompletedCount = $todayCompletedTasks->flatten(1)->count();

        // Enrich members with computed status
        $enrichedMembers = $allTeamMembers->map(function ($member) use ($todayAttendances, $todayLeaves, $monthlyAttendances, $todayCompletedTasks) {
            $att = $todayAttendances->get($member->id);
            $leave = $todayLeaves->get($member->id);

            $status = 'not_clocked_in';
            if ($leave) {
                $status = 'on_leave';
            } elseif ($att) {
                $status = $att->status; // present, late, half_day, absent
            }

            // Monthly stats
            $monthRecords = $monthlyAttendances->get($member->id, collect());
            $presentDays = $monthRecords->whereIn('status', ['present', 'late', 'half_day'])->count();
            $lateDays = $monthRecords->where('status', 'late')->count();
            $totalMinutes = $monthRecords->sum('total_minutes');
            $hours = floor($totalMinutes / 60);
            $mins = $totalMinutes % 60;

            $member->today_attendance = $att;
            $member->today_leave = $leave;
            $member->computed_status = $status;
            $member->month_present_days = $presentDays;
            $member->month_late_days = $lateDays;
            $member->month_total_hours = "{$hours}h {$mins}m";
            $member->today_tasks_completed_count = $todayCompletedTasks->get($member->id, collect())->count();

            return $member;
        });

        // Attendance status filter
        if ($statusFilter = $request->string('status')->trim()->value()) {
            $enrichedMembers = $enrichedMembers->filter(function ($m) use ($statusFilter) {
                if ($statusFilter === 'present') {
                    return in_array($m->computed_status, ['present', 'late']);
                }
                if ($statusFilter === 'on_leave') {
                    return $m->computed_status === 'on_leave';
                }
                if ($statusFilter === 'not_clocked_in') {
                    return in_array($m->computed_status, ['not_clocked_in', 'absent']);
                }
                return true;
            });
        }

        // Metrics
        $totalCount = $allTeamMembers->count();
        $presentTodayCount = $allTeamMembers->filter(fn ($m) => in_array($m->computed_status ?? '', ['present', 'late']))->count();
        $onLeaveTodayCount = $todayLeaves->count();
        $notClockedInCount = max(0, $totalCount - $presentTodayCount - $onLeaveTodayCount);
        $pendingLeavesCount = $pendingLeaves->count();

        // Available designations in current team for filter dropdown
        $designations = $allTeamMembers->pluck('designation')->filter()->unique()->values();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'members' => $enrichedMembers->values()->map(fn (User $member) => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'emp_id' => $member->emp_id,
                    'designation' => $member->designation,
                    'department' => $member->department,
                    'avatar_url' => $member->avatar_url,
                    'status' => $member->computed_status,
                    'check_in' => $member->today_attendance?->check_in
                        ? Carbon::parse($member->today_attendance->check_in)->format('h:i A')
                        : null,
                    'check_out' => $member->today_attendance?->check_out
                        ? Carbon::parse($member->today_attendance->check_out)->format('h:i A')
                        : null,
                    'leave_type' => $member->today_leave?->leaveType?->name,
                    'month_present_days' => $member->month_present_days,
                    'month_late_days' => $member->month_late_days,
                    'month_total_hours' => $member->month_total_hours,
                    'today_tasks_completed' => $member->today_tasks_completed_count,
                    'has_tasks' => $member->hasTasks(),
                ])->values(),
                'metrics' => [
                    'total' => $totalCount,
                    'present' => $presentTodayCount,
                    'on_leave' => $onLeaveTodayCount,
                    'not_clocked_in' => $notClockedInCount,
                    'pending_leaves' => $pendingLeavesCount,
                    'tasks_today' => $todayTeamTasksCompletedCount,
                ],
                'pending_leaves' => $pendingLeaves->take(3)->map(fn (LeaveRequest $leave) => [
                    'id' => $leave->id,
                    'user_name' => $leave->user?->name,
                    'leave_type' => $leave->leaveType?->name ?? 'Leave',
                    'total_days' => $leave->total_days,
                ])->values(),
                'designations' => $designations,
                'abilities' => [
                    'tasks' => $currentUser->hasTasks(),
                    'approve_leaves' => Gate::allows('leaves.approve'),
                ],
            ]]);
        }

        return view('team.index', [
            'members' => $enrichedMembers,
            'totalCount' => $totalCount,
            'presentTodayCount' => $presentTodayCount,
            'onLeaveTodayCount' => $onLeaveTodayCount,
            'notClockedInCount' => $notClockedInCount,
            'pendingLeavesCount' => $pendingLeavesCount,
            'pendingLeaves' => $pendingLeaves,
            'todayTeamTasksCompletedCount' => $todayTeamTasksCompletedCount,
            'designations' => $designations,
            'currentUser' => $currentUser,
            // Resolved in one batch: the roster is a list, and a per-row frame lookup is
            // exactly the N+1 the plan rules out.
            'displays' => app(\App\Gamification\Frames\Services\FrameDisplayResolver::class)
                ->resolveMany($enrichedMembers, $currentUser),
        ]);
    }

    /**
     * Display a team member's profile, attendance history, and leave balances.
     */
    public function show(Request $request, User $user)
    {
        abort_unless(Gate::allows('team.view'), 403);

        $currentUser = $request->user();

        // Check if current user is allowed to view this member
        if (! $currentUser->isAdmin()) {
            $isDirectReport = ((int) $user->manager_id === (int) $currentUser->id);
            $isSameDept = ($currentUser->department && $user->department === $currentUser->department);

            if (! $isDirectReport && ! $isSameDept) {
                abort(403, 'You do not have permission to view this team member.');
            }
        }

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => $this->memberProfile($user)]);
        }

        return redirect()->route('admin.users.show', $user);
    }

    private function memberProfile(User $user): array
    {
        $today = Carbon::today();
        $startOfMonth = Carbon::today()->startOfMonth();
        $endOfMonth = Carbon::today()->endOfMonth();

        $monthRecords = Attendance::where('user_id', $user->id)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->orderByDesc('date')
            ->get();

        $presentDays = $monthRecords->whereIn('status', ['present', 'late', 'half_day'])->count();
        $lateDays = $monthRecords->where('status', 'late')->count();
        $absentDays = $monthRecords->where('status', 'absent')->count();
        $totalMinutes = (int) $monthRecords->sum('total_minutes');

        $todayAttendance = $monthRecords->first(fn ($record) => $record->date?->isSameDay($today));
        $todayLeave = LeaveRequest::with('leaveType')
            ->where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->first();

        $status = 'not_clocked_in';
        if ($todayLeave) {
            $status = 'on_leave';
        } elseif ($todayAttendance) {
            $status = $todayAttendance->status;
        }

        $recentAttendance = Attendance::where('user_id', $user->id)
            ->orderByDesc('date')
            ->take(20)
            ->get()
            ->map(fn (Attendance $record) => [
                'id' => $record->id,
                'date' => $record->date?->toDateString(),
                'status' => $record->status,
                'check_in' => $record->check_in ? Carbon::parse($record->check_in)->format('h:i A') : null,
                'check_out' => $record->check_out ? Carbon::parse($record->check_out)->format('h:i A') : null,
                'total_hours' => sprintf('%dh %02dm', intdiv((int) $record->total_minutes, 60), (int) $record->total_minutes % 60),
            ]);

        $recentLeaves = LeaveRequest::with('leaveType')
            ->where('user_id', $user->id)
            ->orderByDesc('start_date')
            ->take(10)
            ->get()
            ->map(fn (LeaveRequest $leave) => [
                'id' => $leave->id,
                'leave_type' => $leave->leaveType?->name ?? 'Leave',
                'start_date' => $leave->start_date?->toDateString(),
                'end_date' => $leave->end_date?->toDateString(),
                'total_days' => (float) $leave->total_days,
                'status' => $leave->status,
                'reason' => $leave->reason,
            ]);

        $pendingTasks = \App\Models\Task::where('assigned_to', $user->id)
            ->whereIn('status', ['open', 'in_progress'])
            ->count();
        $completedThisMonth = \App\Models\Task::where('assigned_to', $user->id)
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startOfMonth, $endOfMonth])
            ->count();

        return [
            'member' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'emp_id' => $user->emp_id,
                'designation' => $user->designation,
                'department' => $user->department,
                'avatar_url' => $user->avatar_url,
                'manager_name' => $user->manager?->name,
                'joined_at' => $user->created_at?->toDateString(),
            ],
            'today' => [
                'status' => $status,
                'check_in' => $todayAttendance?->check_in ? Carbon::parse($todayAttendance->check_in)->format('h:i A') : null,
                'check_out' => $todayAttendance?->check_out ? Carbon::parse($todayAttendance->check_out)->format('h:i A') : null,
                'leave_type' => $todayLeave?->leaveType?->name,
            ],
            'month' => [
                'label' => $startOfMonth->format('F Y'),
                'present_days' => $presentDays,
                'late_days' => $lateDays,
                'absent_days' => $absentDays,
                'total_hours' => sprintf('%dh %02dm', intdiv($totalMinutes, 60), $totalMinutes % 60),
                'pending_tasks' => $pendingTasks,
                'completed_this_month' => $completedThisMonth,
            ],
            'recent_attendance' => $recentAttendance,
            'recent_leaves' => $recentLeaves,
        ];
    }
}
