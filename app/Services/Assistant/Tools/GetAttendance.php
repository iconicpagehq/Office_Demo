<?php

namespace App\Services\Assistant\Tools;

use App\Models\Attendance;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use App\Services\AttendanceDayStatus;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class GetAttendance extends Tool
{
    private const STATUSES = ['present', 'late', 'half_day', 'absent', 'on_leave', 'holiday', 'not_punched_in'];

    public function name(): string
    {
        return 'get_attendance';
    }

    protected function description(): string
    {
        return 'Attendance for one day (default today) or a month summary per employee. Use for present, absent, late, on leave or not punched in. Absence is marked later, so when asked who is absent today also report not_punched_in_count.';
    }

    protected function properties(): array
    {
        return [
            'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'month' => ['type' => 'string', 'description' => 'YYYY-MM, gives a per-employee summary'],
            'employee_id' => ['type' => 'integer'],
            'department' => ['type' => 'string'],
            'status' => ['type' => 'string', 'enum' => self::STATUSES, 'description' => 'Only for a single day'],
        ];
    }

    public function rules(): array
    {
        return [
            'date' => ['date_format:Y-m-d'],
            'month' => ['date_format:Y-m'],
            'employee_id' => ['integer'],
            'department' => ['string', 'max:100'],
            'status' => [Rule::in(self::STATUSES)],
        ];
    }

    public function run(array $args, User $user): ToolResult
    {
        $employees = $this->employees()
            ->when(isset($args['employee_id']), fn ($q) => $q->whereKey($args['employee_id']))
            ->when(! empty($args['department']), fn ($q) => $q->where('department', $args['department']))
            ->orderBy('name')
            ->get(['id', 'name', 'department']);

        return ! empty($args['month'])
            ? $this->month($employees, $args['month'])
            : $this->day($employees, $args['date'] ?? Carbon::today()->toDateString(), $args['status'] ?? null);
    }

    private function day(Collection $employees, string $date, ?string $status): ToolResult
    {
        $ids = $employees->pluck('id');
        $attendance = Attendance::whereIn('user_id', $ids)->whereDate('date', $date)->get()->keyBy('user_id');
        $leaves = LeaveRequest::whereIn('user_id', $ids)->where('status', 'approved')
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->get()->keyBy('user_id');

        $rows = $employees->map(function (User $employee) use ($attendance, $leaves) {
            $record = $attendance->get($employee->id);
            $state = AttendanceDayStatus::for($record, $leaves->get($employee->id));

            return [
                'id' => $employee->id,
                'name' => $employee->name,
                'department' => $employee->department,
                'state' => $state,
                'check_in' => $record?->check_in ? substr((string) $record->check_in, 0, 5) : null,
                'check_out' => $record?->check_out ? substr((string) $record->check_out, 0, 5) : null,
            ];
        });

        $counts = $rows->countBy('state')->all();
        $notPunchedIn = fn (array $row) => $row['check_in'] === null && ! in_array($row['state'], ['on_leave', 'holiday'], true);

        $notPunchedInCount = $rows->filter($notPunchedIn)->count();

        if ($status !== null) {
            $rows = $rows->filter($status === 'not_punched_in' ? $notPunchedIn : fn (array $row) => $row['state'] === $status);
        }

        $total = $rows->count();
        $rows = $rows->take(self::MAX_ROWS)
            ->map(fn (array $row) => ['status' => ucfirst(str_replace('_', ' ', $row['state']))] + $row + ['_href' => '/admin/users/'.$row['id']])
            ->values()->all();

        $blocks = $rows === [] ? [] : [self::table('Attendance on '.Carbon::parse($date)->format('d M Y'), [
            self::column('name', 'Name'), self::column('department', 'Department'), self::column('status', 'Status'),
            self::column('check_in', 'In'), self::column('check_out', 'Out'),
        ], $rows, $total)];

        return new ToolResult([
            'date' => $date,
            'holiday' => Holiday::whereDate('date', $date)->value('name'),
            'weekly_off' => Carbon::parse($date)->isSunday(),
            'employees_checked' => $employees->count(),
            'counts_by_state' => $counts,
            'matching_count' => $total,
            // "absent" exists only once it has been marked; early in the day the
            // people who are missing are here instead.
            'not_punched_in_count' => $notPunchedInCount,
            'employees' => array_map(fn (array $r) => collect($r)->except(['_href', 'status'])->all(), $rows),
        ], $blocks, count($rows));
    }

    private function month(Collection $employees, string $month): ToolResult
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $records = Attendance::whereIn('user_id', $employees->pluck('id'))
            ->whereBetween('date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateTimeString()])
            ->get()->groupBy('user_id');

        $rows = $employees->take(self::MAX_ROWS)->map(function (User $employee) use ($records) {
            $mine = $records->get($employee->id, collect());
            $by = $mine->countBy('status');

            return [
                'id' => $employee->id,
                'name' => $employee->name,
                'present' => (int) ($by['present'] ?? 0),
                'late' => (int) ($by['late'] ?? 0),
                'half_day' => (int) ($by['half_day'] ?? 0),
                'absent' => (int) ($by['absent'] ?? 0),
                'on_leave' => (int) ($by['on_leave'] ?? 0),
                'hours' => round($mine->sum('total_minutes') / 60, 1),
                '_href' => '/admin/users/'.$employee->id,
            ];
        })->values()->all();

        $blocks = $rows === [] ? [] : [self::table('Attendance for '.$start->format('F Y'), [
            self::column('name', 'Name'), self::column('present', 'Present', 'number'), self::column('late', 'Late', 'number'),
            self::column('half_day', 'Half day', 'number'), self::column('absent', 'Absent', 'number'),
            self::column('on_leave', 'Leave', 'number'), self::column('hours', 'Hours', 'number'),
        ], $rows, $employees->count())];

        return new ToolResult([
            'month' => $month,
            'total_count' => $employees->count(),
            'employees' => array_map(fn (array $r) => collect($r)->except('_href')->all(), $rows),
        ], $blocks, count($rows));
    }
}
