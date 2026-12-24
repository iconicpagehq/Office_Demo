<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\LeaveRequest;

/**
 * One person's state on one day. An approved leave wins over any attendance row.
 */
class AttendanceDayStatus
{
    public const NOT_CLOCKED_IN = 'not_clocked_in';

    public static function for(?Attendance $attendance, ?LeaveRequest $approvedLeave): string
    {
        if ($approvedLeave) {
            return 'on_leave';
        }

        return $attendance->status ?? self::NOT_CLOCKED_IN;
    }
}
