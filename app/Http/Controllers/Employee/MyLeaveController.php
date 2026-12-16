<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Concerns\SerializesAdmin;
use App\Http\Controllers\Controller;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MyLeaveController extends Controller
{
    use SerializesAdmin;
    /**
     * Display personal leave balances and history of applied leaves.
     */
    public function index(Request $request)
    {
        if ($request->user()?->isAdmin()) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Admin accounts do not have personal leave allocations.'], 403);
            }

            return redirect()->route('admin.leaves.index')->with('info', 'Admin accounts do not have personal leave allocations.');
        }

        abort_unless(Gate::allows('my_leaves.view'), 403);

        $user = $request->user();

        // 1. Employee's leave balances
        $balances = EmployeeLeaveBalance::where('user_id', $user->id)
            ->where('year', now()->year)
            ->with('leaveType')
            ->get();

        // If balances don't exist yet for this user, populate initial default balances
        if ($balances->isEmpty()) {
            $types = LeaveType::where('is_active', true)->get();
            foreach ($types as $type) {
                EmployeeLeaveBalance::getOrCreateForUser($user->id, $type->id, now()->year);
            }
            $balances = EmployeeLeaveBalance::where('user_id', $user->id)
                ->where('year', now()->year)
                ->with('leaveType')
                ->get();
        }

        // 2. Employee's own applied leave requests
        $myLeaves = LeaveRequest::where('user_id', $user->id)
            ->with(['leaveType', 'approver'])
            ->latest('created_at')
            ->paginate(15);

        // Active leave types for application form
        $leaveTypes = LeaveType::where('is_active', true)->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'user' => $this->adminUserSummary($user),
                'balances' => $balances->map(fn (EmployeeLeaveBalance $balance) => $this->adminBalancePayload($balance))->values(),
                'leaves' => $myLeaves->through(fn (LeaveRequest $leave) => $this->adminLeavePayload($leave)),
                'leave_types' => $leaveTypes->map(fn (LeaveType $type) => $this->adminLeaveTypePayload($type))->values(),
                'abilities' => [
                    'create' => Gate::allows('my_leaves.create'),
                ],
            ]]);
        }

        return view('employee.leaves.index', [
            'user' => $user,
            'balances' => $balances,
            'myLeaves' => $myLeaves,
            'leaveTypes' => $leaveTypes,
        ]);
    }

    /**
     * Submit a new leave application.
     */
    public function store(Request $request)
    {
        if ($request->user()?->isAdmin()) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Admin accounts do not apply for leaves.'], 403);
            }

            return redirect()->route('admin.leaves.index')->with('info', 'Admin accounts do not apply for leaves.');
        }

        abort_unless(Gate::allows('my_leaves.create'), 403);

        $validated = $request->validate([
            'leave_type_id' => ['required', 'exists:leave_types,id'],
            'start_date' => ['required', 'date', 'after_or_equal:today'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'is_half_day' => ['sometimes', 'boolean'],
            'half_day_type' => ['nullable', 'string', 'in:first_half,second_half'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        $start = Carbon::parse($validated['start_date']);
        $end = Carbon::parse($validated['end_date']);
        $isHalfDay = $request->boolean('is_half_day');

        if ($isHalfDay) {
            $totalDays = 0.5;
            $end = $start->copy(); // Half-day is on a single day
        } else {
            // Count working days (excluding Sundays)
            $totalDays = 0;
            $period = CarbonPeriod::create($start, $end);
            foreach ($period as $date) {
                if ($date->dayOfWeek !== Carbon::SUNDAY) {
                    $totalDays++;
                }
            }
            if ($totalDays == 0) {
                $totalDays = 1;
            }
        }

        $leaveType = LeaveType::findOrFail($validated['leave_type_id']);
        $balance = EmployeeLeaveBalance::getOrCreateForUser($user->id, $leaveType->id, $start->year);
        $available = max(0.0, (float) $balance->allocated_days - (float) $balance->used_days - (float) $balance->pending_days);

        if ($available <= 0 || $totalDays > $available) {
            $errorMessage = $available <= 0
                ? "You have 0 {$leaveType->name} days remaining for {$start->year}."
                : "You only have {$available} {$leaveType->name} day(s) remaining (requested {$totalDays}).";

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $errorMessage,
                    'errors' => ['leave_type_id' => [$errorMessage]],
                ], 422);
            }

            return redirect()->back()->withInput()->withErrors(['leave_type_id' => $errorMessage]);
        }

        $leaveRequest = DB::transaction(function () use ($user, $validated, $start, $end, $totalDays, $isHalfDay, $balance) {
            $created = LeaveRequest::create([
                'user_id' => $user->id,
                'leave_type_id' => $validated['leave_type_id'],
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'total_days' => $totalDays,
                'is_half_day' => $isHalfDay,
                'half_day_type' => $isHalfDay ? ($validated['half_day_type'] ?? 'first_half') : null,
                'reason' => $validated['reason'],
                'status' => 'pending',
                'action_by' => null,
                'action_at' => null,
            ]);

            $balance->pending_days = (float) $balance->pending_days + $totalDays;
            $balance->save();

            return $created;
        });

        // The approvers need to know a request is waiting for them.
        app(\App\Services\NotificationDispatcher::class)
            ->leaveRequested($leaveRequest);

        $message = 'Your leave request has been submitted successfully to your manager for review.';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['leave' => $this->adminLeavePayload($leaveRequest->fresh())],
            ], 201);
        }

        return redirect()->route('my-leaves.index')
            ->with('success', $message);
    }
}
