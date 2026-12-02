<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns approved loss-of-pay leave into the payroll deduction for a month.
 */
class PayrollLeaveDeductionService
{
    /**
     * Leave summary for many users in one payroll month (single query).
     *
     * @param  iterable<User>  $users  Users with their `salary` relation loaded.
     * @return array<int, array{days: float, daily_rate: float, deduction: float}>
     */
    public function summarize(iterable $users, int $year, int $month): array
    {
        $users = $users instanceof Collection ? $users : collect($users);

        if ($users->isEmpty()) {
            return [];
        }

        [$periodStart, $periodEnd, $daysInMonth] = $this->period($year, $month);

        $requestsByUser = LeaveRequest::query()
            ->whereIn('user_id', $users->pluck('id')->all())
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $periodEnd->toDateString())
            ->whereDate('end_date', '>=', $periodStart->toDateString())
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', false))
            ->get(['user_id', 'start_date', 'end_date', 'is_half_day'])
            ->groupBy('user_id');

        $summary = [];

        foreach ($users as $user) {
            $salary = $user->salary;

            $basic = $salary ? (float) $salary->basic_salary : 0.0;
            $hra = $salary ? (float) $salary->hra : 0.0;
            $allowances = $salary
                ? (float) $salary->conveyance_allowance + (float) $salary->special_allowance + (float) $salary->other_allowances
                : 0.0;

            $summary[$user->getKey()] = $this->build(
                $requestsByUser->get($user->getKey(), collect()),
                $basic,
                $hra,
                $allowances,
                $periodStart,
                $periodEnd,
                $daysInMonth,
            );
        }

        return $summary;
    }

    /**
     * Leave summary using explicit pay figures — used when editing a payroll
     * record whose earnings may no longer match the salary structure.
     *
     * @return array{days: float, daily_rate: float, deduction: float}
     */
    public function forPayroll(User $user, int $year, int $month, float $basic, float $hra, float $allowances): array
    {
        [$periodStart, $periodEnd, $daysInMonth] = $this->period($year, $month);

        $requests = LeaveRequest::query()
            ->where('user_id', $user->getKey())
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $periodEnd->toDateString())
            ->whereDate('end_date', '>=', $periodStart->toDateString())
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', false))
            ->get(['user_id', 'start_date', 'end_date', 'is_half_day']);

        return $this->build($requests, $basic, $hra, $allowances, $periodStart, $periodEnd, $daysInMonth);
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: int}
     */
    private function period(int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();

        return [$start, $start->copy()->endOfMonth()->startOfDay(), (int) $start->daysInMonth];
    }

    /**
     * @param  iterable<LeaveRequest>  $requests
     * @return array{days: float, daily_rate: float, deduction: float}
     */
    private function build(iterable $requests, float $basic, float $hra, float $allowances, Carbon $periodStart, Carbon $periodEnd, int $daysInMonth): array
    {
        $days = 0.0;

        foreach ($requests as $request) {
            $days += $this->daysWithinPeriod($request, $periodStart, $periodEnd);
        }

        $days = round($days, 1);

        // Leave is priced against fixed pay only; bonuses and overtime stay whole.
        $fixedPay = $basic + $hra + $allowances;
        $dailyRate = $daysInMonth > 0 ? $fixedPay / $daysInMonth : 0.0;
        $deduction = $fixedPay > 0 ? min($fixedPay, round($days * $dailyRate, 2)) : 0.0;

        return [
            'days' => $days,
            'daily_rate' => round($dailyRate, 2),
            'deduction' => round($deduction, 2),
        ];
    }

    private function daysWithinPeriod(LeaveRequest $request, Carbon $periodStart, Carbon $periodEnd): float
    {
        $leaveStart = $request->start_date->copy()->startOfDay();
        $leaveEnd = $request->end_date->copy()->startOfDay();

        $from = $leaveStart->greaterThan($periodStart) ? $leaveStart : $periodStart->copy();
        $to = $leaveEnd->lessThan($periodEnd) ? $leaveEnd : $periodEnd->copy();

        if ($to->lessThan($from)) {
            return 0.0;
        }

        if ($request->is_half_day) {
            return 0.5;
        }

        return (float) ($from->diffInDays($to) + 1);
    }
}