<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\User;
use Carbon\Carbon;

/**
 * Shared JSON shapes for the Admin / HR module so the SPA never has to guess
 * at column names, and each controller stays focused on its query.
 */
trait SerializesAdmin
{
    protected function adminUserSummary(User $user): array
    {
        $user->loadMissing(['roles:id,name', 'manager:id,name']);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'emp_id' => $user->emp_id,
            'department' => $user->department,
            'designation' => $user->designation,
            'level' => $user->level,
            'avatar_url' => $user->avatar_url,
            'is_active' => (bool) $user->is_active,
            'roles' => $user->roles->pluck('name')->values()->all(),
            'manager' => $user->manager ? ['id' => $user->manager->id, 'name' => $user->manager->name] : null,
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    protected function adminAttendancePayload(Attendance $attendance): array
    {
        $attendance->loadMissing('user:id,name,emp_id,department,designation,avatar');

        return [
            'id' => $attendance->id,
            'user_id' => $attendance->user_id,
            'user' => $attendance->user ? $this->adminUserSummary($attendance->user) : null,
            'date' => $attendance->date?->toDateString(),
            'status' => $attendance->status,
            'check_in' => $attendance->check_in,
            'check_out' => $attendance->check_out,
            'total_minutes' => (int) $attendance->total_minutes,
            'working_hours' => $attendance->working_hours_formatted,
            'notes' => $attendance->notes,
            'marked_by' => $attendance->marked_by,
        ];
    }

    protected function adminLeavePayload(LeaveRequest $leave): array
    {
        $leave->loadMissing(['user:id,name,emp_id,department,designation,avatar', 'leaveType', 'approver:id,name']);

        return [
            'id' => $leave->id,
            'user' => $leave->user ? $this->adminUserSummary($leave->user) : null,
            'leave_type' => $leave->leaveType ? [
                'id' => $leave->leaveType->id,
                'name' => $leave->leaveType->name,
                'code' => $leave->leaveType->code,
                'is_paid' => (bool) $leave->leaveType->is_paid,
            ] : null,
            'start_date' => $leave->start_date?->toDateString(),
            'end_date' => $leave->end_date?->toDateString(),
            'total_days' => (float) $leave->total_days,
            'is_half_day' => (bool) $leave->is_half_day,
            'half_day_type' => $leave->half_day_type,
            'reason' => $leave->reason,
            'status' => $leave->status,
            'admin_remarks' => $leave->admin_remarks,
            'approver' => $leave->approver ? ['id' => $leave->approver->id, 'name' => $leave->approver->name] : null,
            'action_at' => $leave->action_at?->toIso8601String(),
            'created_at' => $leave->created_at?->toIso8601String(),
        ];
    }

    protected function adminLeaveTypePayload(LeaveType $type): array
    {
        return [
            'id' => $type->id,
            'name' => $type->name,
            'code' => $type->code,
            'days_allowed_per_year' => (float) $type->days_allowed_per_year,
            'is_paid' => (bool) $type->is_paid,
            'requires_approval' => (bool) $type->requires_approval,
            'is_active' => (bool) $type->is_active,
            'requests_count' => $type->requests_count ?? null,
        ];
    }

    protected function adminBalancePayload($balance): array
    {
        return [
            'id' => $balance->id,
            'year' => (int) $balance->year,
            'allocated_days' => (float) $balance->allocated_days,
            'used_days' => (float) $balance->used_days,
            'pending_days' => (float) $balance->pending_days,
            'remaining_days' => (float) $balance->remaining_days,
            'leave_type' => $balance->leaveType ? [
                'id' => $balance->leaveType->id,
                'name' => $balance->leaveType->name,
                'code' => $balance->leaveType->code,
            ] : null,
        ];
    }

    protected function adminHolidayPayload(Holiday $holiday): array
    {
        $holiday->loadMissing('creator:id,name');

        return [
            'id' => $holiday->id,
            'name' => $holiday->name,
            'date' => $holiday->date?->toDateString(),
            'description' => $holiday->description,
            'creator' => $holiday->creator ? ['id' => $holiday->creator->id, 'name' => $holiday->creator->name] : null,
            'created_at' => $holiday->created_at?->toIso8601String(),
        ];
    }

    protected function adminSalaryPayload(?EmployeeSalary $salary, ?User $user = null): ?array
    {
        if (! $salary) {
            return null;
        }

        return [
            'id' => $salary->id,
            'user_id' => $salary->user_id,
            'basic_salary' => (float) $salary->basic_salary,
            'hra' => (float) $salary->hra,
            'conveyance_allowance' => (float) $salary->conveyance_allowance,
            'special_allowance' => (float) $salary->special_allowance,
            'other_allowances' => (float) $salary->other_allowances,
            'gross_salary' => (float) $salary->gross_salary,
            'provident_fund' => (float) $salary->provident_fund,
            'professional_tax' => (float) $salary->professional_tax,
            'tds' => (float) $salary->tds,
            'other_deductions' => (float) $salary->other_deductions,
            'total_deductions' => (float) $salary->total_deductions,
            'net_salary' => (float) $salary->net_salary,
            'payment_method' => $salary->payment_method,
            'bank_name' => $salary->bank_name,
            'account_number' => $salary->account_number,
            'ifsc_code' => $salary->ifsc_code,
            'pan_number' => $salary->pan_number,
            'notes' => $salary->notes,
            'approval_status' => $salary->approval_status,
            'rejection_reason' => $salary->rejection_reason,
            'approved_at' => $salary->approved_at?->toIso8601String(),
            'submitted_by' => $salary->relationLoaded('submittedBy') && $salary->submittedBy
                ? ['id' => $salary->submittedBy->id, 'name' => $salary->submittedBy->name]
                : null,
            'approved_by' => $salary->relationLoaded('approvedBy') && $salary->approvedBy
                ? ['id' => $salary->approvedBy->id, 'name' => $salary->approvedBy->name]
                : null,
        ];
    }

    protected function adminPayrollPayload(Payroll $payroll): array
    {
        $payroll->loadMissing(['user:id,name,email,emp_id,department,designation,avatar', 'creator:id,name']);

        return [
            'id' => $payroll->id,
            'payroll_code' => $payroll->payroll_code,
            'payroll_year' => (int) $payroll->payroll_year,
            'payroll_month' => (int) $payroll->payroll_month,
            'period_label' => $payroll->period_label,
            'user' => $payroll->user ? $this->adminUserSummary($payroll->user) : null,
            'basic_salary' => (float) $payroll->basic_salary,
            'hra' => (float) $payroll->hra,
            'allowances' => (float) $payroll->allowances,
            'bonus' => (float) $payroll->bonus,
            'overtime_pay' => (float) $payroll->overtime_pay,
            'gross_salary' => (float) $payroll->gross_salary,
            'provident_fund' => (float) $payroll->provident_fund,
            'professional_tax' => (float) $payroll->professional_tax,
            'tds' => (float) $payroll->tds,
            'other_deductions' => (float) $payroll->other_deductions,
            'unpaid_leave_days' => (float) $payroll->unpaid_leave_days,
            'leave_deduction' => (float) $payroll->leave_deduction,
            'total_deductions' => (float) $payroll->total_deductions,
            'net_salary' => (float) $payroll->net_salary,
            'payment_status' => $payroll->payment_status,
            'payment_date' => $payroll->payment_date?->toDateString(),
            'payment_method' => $payroll->payment_method,
            'transaction_reference' => $payroll->transaction_reference,
            'payslip_sent_at' => $payroll->payslip_sent_at?->toIso8601String(),
            'notes' => $payroll->notes,
            'creator' => $payroll->creator ? ['id' => $payroll->creator->id, 'name' => $payroll->creator->name] : null,
            'created_at' => $payroll->created_at?->toIso8601String(),
        ];
    }

    protected function adminAuditPayload(AuditLog $log): array
    {
        $log->loadMissing('user:id,name,email');

        return [
            'id' => $log->id,
            'action' => $log->action,
            'module' => $log->module,
            'record_id' => $log->record_id,
            'user' => $log->user ? ['id' => $log->user->id, 'name' => $log->user->name, 'email' => $log->user->email] : null,
            'old_values' => $log->old_values,
            'new_values' => $log->new_values,
            'ip_address' => $log->ip_address,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    protected function adminMonthlyAttendanceRow(User $employee, $records): array
    {
        $records = collect($records);

        return [
            'user' => $this->adminUserSummary($employee),
            'present' => $records->where('status', 'present')->count(),
            'late' => $records->where('status', 'late')->count(),
            'half_day' => $records->where('status', 'half_day')->count(),
            'absent' => $records->where('status', 'absent')->count(),
            'on_leave' => $records->where('status', 'on_leave')->count(),
            'holiday' => $records->where('status', 'holiday')->count(),
            'total_minutes' => (int) $records->sum('total_minutes'),
            'days' => $records->mapWithKeys(fn ($record) => [
                Carbon::parse($record->date)->toDateString() => $record->status,
            ])->all(),
        ];
    }
}