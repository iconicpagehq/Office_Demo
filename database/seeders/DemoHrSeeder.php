<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\User;
use App\Services\PayrollLeaveDeductionService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class DemoHrSeeder extends Seeder
{
    /**
     * @var array<string, string>
     */
    private const SALARY_BANDS = [
        'sales_manager' => 'manager',
        'marketing_manager' => 'manager',
        'development_manager' => 'manager',
        'hr_manager' => 'manager',
        'sales_tl' => 'senior',
        'dev_senior' => 'senior',
        'sales_exec' => 'staff',
        'marketing_exec' => 'staff',
        'dev_mid' => 'staff',
        'hr_exec' => 'staff',
        'sales_intern' => 'intern',
        'marketing_intern' => 'intern',
        'dev_intern' => 'intern',
    ];

    private const BANDS = [
        'manager' => ['basic' => 70000, 'hra' => 28000, 'conveyance' => 5000, 'special' => 15000, 'other' => 5000, 'pf' => 8400, 'pt' => 200, 'tds' => 8000],
        'senior' => ['basic' => 55000, 'hra' => 22000, 'conveyance' => 4000, 'special' => 10000, 'other' => 3000, 'pf' => 6600, 'pt' => 200, 'tds' => 5000],
        'staff' => ['basic' => 35000, 'hra' => 14000, 'conveyance' => 3000, 'special' => 6000, 'other' => 2000, 'pf' => 4200, 'pt' => 200, 'tds' => 2000],
        'intern' => ['basic' => 15000, 'hra' => 6000, 'conveyance' => 1500, 'special' => 0, 'other' => 0, 'pf' => 0, 'pt' => 0, 'tds' => 0],
    ];

    public function run(): void
    {
        $adminId = User::where('email', 'admin@iconicpages.com')->value('id') ?? 1;
        $hrManagerId = User::where('email', DemoUserSeeder::email('hr_manager'))->value('id') ?? $adminId;

        $this->seedHolidays($hrManagerId);
        $this->seedLeaveRequests($hrManagerId);
        $this->seedAttendance($hrManagerId);
        $this->seedLeaveBalances();
        $this->seedSalaries($adminId);
        $this->seedPayrolls($adminId);
    }

    protected function seedHolidays(int $hrManagerId): void
    {
        $holidays = [
            ['name' => 'Republic Day', 'date' => '2026-01-26', 'description' => 'National holiday.'],
            ['name' => 'Holi', 'date' => '2026-03-04', 'description' => 'Festival of colours.'],
            ['name' => 'Independence Day', 'date' => '2026-08-15', 'description' => 'National holiday.'],
            ['name' => 'Gandhi Jayanti', 'date' => '2026-10-02', 'description' => 'National holiday.'],
            ['name' => 'Diwali', 'date' => '2026-11-08', 'description' => 'Festival of lights.'],
            ['name' => 'Christmas', 'date' => '2026-12-25', 'description' => 'Christmas Day.'],
            ['name' => 'New Year', 'date' => '2027-01-01', 'description' => 'New Year holiday.'],
        ];

        foreach ($holidays as $holiday) {
            Holiday::updateOrCreate(
                ['date' => $holiday['date']],
                [
                    'name' => $holiday['name'],
                    'description' => $holiday['description'],
                    'created_by' => $hrManagerId,
                ]
            );
        }
    }

    protected function seedLeaveRequests(int $hrManagerId): void
    {
        $requests = [
            ['user' => 'dev_senior', 'type' => 'LOP', 'start' => '2026-10-12', 'end' => '2026-10-13', 'status' => 'approved', 'reason' => 'Personal emergency at home.'],
            ['user' => 'dev_senior', 'type' => 'LOP', 'start' => '2026-11-17', 'end' => '2026-11-20', 'status' => 'approved', 'reason' => 'Family function out of town.'],
            ['user' => 'sales_intern', 'type' => 'CL', 'start' => '2026-11-24', 'end' => '2026-11-25', 'status' => 'approved', 'reason' => 'College semester exam.'],
            ['user' => 'marketing_exec', 'type' => 'SL', 'start' => '2026-11-27', 'end' => '2026-11-27', 'half_day' => true, 'status' => 'approved', 'reason' => 'Migraine, working half day.'],
            ['user' => 'dev_mid', 'type' => 'SL', 'start' => '2026-11-05', 'end' => '2026-11-06', 'status' => 'approved', 'reason' => 'Viral fever.'],
            ['user' => 'sales_exec', 'type' => 'CL', 'start' => '2026-11-13', 'end' => '2026-11-13', 'status' => 'approved', 'reason' => 'Personal work.'],
            ['user' => 'sales_tl', 'type' => 'CL', 'start' => '2026-09-22', 'end' => '2026-09-23', 'status' => 'approved', 'reason' => 'Family event.'],
            ['user' => 'hr_exec', 'type' => 'CL', 'start' => '2026-12-21', 'end' => '2026-12-23', 'status' => 'pending', 'reason' => 'Year-end travel.'],
            ['user' => 'development_manager', 'type' => 'PL', 'start' => '2026-12-28', 'end' => '2026-12-31', 'status' => 'pending', 'reason' => 'Planned vacation.'],
            ['user' => 'marketing_intern', 'type' => 'CL', 'start' => '2026-11-10', 'end' => '2026-11-10', 'status' => 'rejected', 'reason' => 'Personal errand.'],
        ];

        foreach ($requests as $request) {
            $userId = User::where('email', DemoUserSeeder::email($request['user']))->value('id');
            $leaveType = LeaveType::where('code', $request['type'])->first();

            if (! $userId || ! $leaveType) {
                continue;
            }

            $start = Carbon::parse($request['start']);
            $end = Carbon::parse($request['end']);
            $isHalfDay = (bool) ($request['half_day'] ?? false);
            $days = $isHalfDay ? 0.5 : (float) ($start->diffInDays($end) + 1);
            $decided = in_array($request['status'], ['approved', 'rejected'], true);

            LeaveRequest::updateOrCreate(
                [
                    'user_id' => $userId,
                    'leave_type_id' => $leaveType->id,
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                ],
                [
                    'total_days' => $days,
                    'is_half_day' => $isHalfDay,
                    'half_day_type' => $isHalfDay ? 'first_half' : null,
                    'reason' => $request['reason'],
                    'status' => $request['status'],
                    'action_by' => $decided ? $hrManagerId : null,
                    'action_at' => $decided ? $start->copy()->subDays(2) : null,
                    'admin_remarks' => $request['status'] === 'rejected' ? 'Rejected due to month-end coverage.' : null,
                ]
            );
        }
    }

    protected function seedAttendance(int $hrManagerId): void
    {
        $employees = User::whereIn('email', array_map([DemoUserSeeder::class, 'email'], array_keys(DemoUserSeeder::ROSTER)))->get();

        $monthStart = now()->startOfMonth();
        $monthEnd = now()->endOfMonth();

        $approvedLeaves = LeaveRequest::query()
            ->where('status', 'approved')
            ->with('leaveType')
            ->whereDate('start_date', '<=', $monthEnd->toDateString())
            ->whereDate('end_date', '>=', $monthStart->toDateString())
            ->get();

        $holidayDates = Holiday::query()
            ->whereYear('date', now()->year)
            ->pluck('date')
            ->map(fn ($date) => Carbon::parse($date)->toDateString())
            ->flip();

        $cursor = $monthStart->copy();
        $today = now()->startOfDay();

        while ($cursor->lessThanOrEqualTo($today)) {
            $dateKey = $cursor->toDateString();

            if ($cursor->isWeekend() || $holidayDates->has($dateKey)) {
                $cursor->addDay();

                continue;
            }

            foreach ($employees as $employee) {
                $leave = $approvedLeaves->first(fn (LeaveRequest $request) => (int) $request->user_id === (int) $employee->id
                    && $cursor->betweenIncluded($request->start_date->copy()->startOfDay(), $request->end_date->copy()->startOfDay()));

                if ($leave) {
                    Attendance::updateOrCreate(
                        ['user_id' => $employee->id, 'date' => $dateKey],
                        [
                            'check_in' => null,
                            'check_out' => null,
                            'total_minutes' => 0,
                            'status' => $leave->is_half_day ? 'half_day' : 'on_leave',
                            'notes' => 'Leave: '.($leave->leaveType?->name ?? 'Leave'),
                            'marked_by' => $hrManagerId,
                        ]
                    );

                    continue;
                }

                $hash = crc32($dateKey.'-'.$employee->id) % 100;

                if ($hash < 3) {
                    Attendance::updateOrCreate(
                        ['user_id' => $employee->id, 'date' => $dateKey],
                        [
                            'check_in' => null,
                            'check_out' => null,
                            'total_minutes' => 0,
                            'status' => 'absent',
                            'notes' => 'Unmarked absence.',
                            'marked_by' => $hrManagerId,
                        ]
                    );

                    continue;
                }

                $late = $hash >= 3 && $hash < 12;
                $checkIn = $cursor->copy()->setTime($late ? 10 : 9, $late ? 5 + ($hash % 20) : 5 + ($hash % 25));
                $checkOut = $cursor->copy()->setTime(18, 15 + ($hash % 30));

                Attendance::updateOrCreate(
                    ['user_id' => $employee->id, 'date' => $dateKey],
                    [
                        'check_in' => $checkIn->format('H:i:s'),
                        'check_out' => $checkOut->format('H:i:s'),
                        'total_minutes' => $checkIn->diffInMinutes($checkOut),
                        'status' => $late ? 'late' : 'present',
                        'notes' => $late ? 'Late arrival.' : null,
                        'marked_by' => $hrManagerId,
                    ]
                );
            }

            $cursor->addDay();
        }
    }

    protected function seedLeaveBalances(): void
    {
        $employees = User::whereIn('email', array_map([DemoUserSeeder::class, 'email'], array_keys(DemoUserSeeder::ROSTER)))->get();
        $types = LeaveType::where('is_active', true)->get();
        $year = now()->year;

        foreach ($employees as $employee) {
            foreach ($types as $type) {
                $used = (float) LeaveRequest::where('user_id', $employee->id)
                    ->where('leave_type_id', $type->id)
                    ->where('status', 'approved')
                    ->whereYear('start_date', $year)
                    ->sum('total_days');

                $pending = (float) LeaveRequest::where('user_id', $employee->id)
                    ->where('leave_type_id', $type->id)
                    ->where('status', 'pending')
                    ->whereYear('start_date', $year)
                    ->sum('total_days');

                $allocated = (float) $type->days_allowed_per_year;

                EmployeeLeaveBalance::updateOrCreate(
                    ['user_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year],
                    [
                        'allocated_days' => $allocated,
                        'used_days' => $used,
                        'pending_days' => $pending,
                        'remaining_days' => max(0, $allocated - $used),
                    ]
                );
            }
        }
    }

    protected function seedSalaries(int $adminId): void
    {
        $employees = User::whereIn('email', array_map([DemoUserSeeder::class, 'email'], array_keys(DemoUserSeeder::ROSTER)))->get();
        $keysByEmail = array_combine(
            array_map([DemoUserSeeder::class, 'email'], array_keys(DemoUserSeeder::ROSTER)),
            array_keys(DemoUserSeeder::ROSTER)
        );

        foreach ($employees as $employee) {
            $key = $keysByEmail[$employee->email] ?? 'sales_exec';
            $band = self::BANDS[self::SALARY_BANDS[$key] ?? 'staff'];
            $digits = str_pad((string) $employee->id, 4, '0', STR_PAD_LEFT);

            $salary = EmployeeSalary::updateOrCreate(
                ['user_id' => $employee->id],
                [
                    'basic_salary' => $band['basic'],
                    'hra' => $band['hra'],
                    'conveyance_allowance' => $band['conveyance'],
                    'special_allowance' => $band['special'],
                    'other_allowances' => $band['other'],
                    'provident_fund' => $band['pf'],
                    'professional_tax' => $band['pt'],
                    'tds' => $band['tds'],
                    'other_deductions' => 0,
                    'payment_method' => 'bank_transfer',
                    'bank_name' => 'HDFC Bank',
                    'account_number' => '50100'.$digits,
                    'ifsc_code' => 'HDFC0001234',
                    'pan_number' => 'ABCDE'.$digits.'F',
                    'notes' => 'Demo salary structure.',
                    'approval_status' => 'approved',
                    'submitted_by' => $adminId,
                    'approved_by' => $adminId,
                    'approved_at' => now()->subDays(45),
                ]
            );

            $salary->computeTotals()->save();
        }
    }

    protected function seedPayrolls(int $adminId): void
    {
        $service = app(PayrollLeaveDeductionService::class);
        $employees = User::whereIn('email', array_map([DemoUserSeeder::class, 'email'], array_keys(DemoUserSeeder::ROSTER)))
            ->with('salary')
            ->get();

        $currentStart = now()->startOfMonth();
        $periods = [
            ['date' => $currentStart->copy()->subMonthNoOverflow(), 'paid' => true],
            ['date' => $currentStart->copy(), 'paid' => false],
        ];

        foreach ($employees as $employee) {
            $salary = $employee->salary;

            if (! $salary) {
                continue;
            }

            $allowances = (float) $salary->conveyance_allowance + (float) $salary->special_allowance + (float) $salary->other_allowances;
            $isManager = in_array($employee->email, [
                DemoUserSeeder::email('sales_manager'),
                DemoUserSeeder::email('marketing_manager'),
                DemoUserSeeder::email('development_manager'),
                DemoUserSeeder::email('hr_manager'),
            ], true);

            foreach ($periods as $period) {
                $year = (int) $period['date']->format('Y');
                $month = (int) $period['date']->format('n');

                $leave = $service->forPayroll(
                    $employee,
                    $year,
                    $month,
                    (float) $salary->basic_salary,
                    (float) $salary->hra,
                    $allowances
                );

                $bonus = $period['paid'] && $isManager ? 5000 : 0;
                $paymentDate = $currentStart->copy()->addDays(4);

                $payroll = Payroll::firstOrNew([
                    'user_id' => $employee->id,
                    'payroll_month' => $month,
                    'payroll_year' => $year,
                ]);

                if (! $payroll->exists) {
                    $payroll->payroll_code = Payroll::generateCode($employee, $year, $month);
                }

                $payroll->fill([
                    'basic_salary' => (float) $salary->basic_salary,
                    'hra' => (float) $salary->hra,
                    'allowances' => $allowances,
                    'bonus' => $bonus,
                    'overtime_pay' => 0,
                    'provident_fund' => (float) $salary->provident_fund,
                    'professional_tax' => (float) $salary->professional_tax,
                    'tds' => (float) $salary->tds,
                    'other_deductions' => 0,
                    'unpaid_leave_days' => $leave['days'],
                    'leave_deduction' => $leave['deduction'],
                    'payment_status' => $period['paid'] ? 'paid' : 'pending',
                    'payment_date' => $period['paid'] ? $paymentDate->toDateString() : null,
                    'payment_method' => $period['paid'] ? 'bank_transfer' : null,
                    'transaction_reference' => $period['paid'] ? 'NEFT-DEMO-'.str_replace('_', '', (string) $employee->emp_id) : null,
                    'payslip_sent_at' => $period['paid'] ? $paymentDate->copy()->addDay() : null,
                    'payslip_sent_count' => $period['paid'] ? 1 : 0,
                    'notes' => 'Demo payroll generated by the seeder.',
                    'created_by' => $adminId,
                ]);

                $payroll->computeTotals()->save();
            }
        }
    }
}