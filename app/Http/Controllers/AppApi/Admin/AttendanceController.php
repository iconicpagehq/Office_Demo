<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Admin\AttendanceController as WebAttendanceController;
use App\Http\Controllers\Api\BaseApiController;
use App\Models\Attendance;
use Illuminate\Http\Request;

class AttendanceController extends BaseApiController
{
    public function daily(Request $request, WebAttendanceController $attendance)
    {
        $request->headers->set('Accept', 'application/json');

        return $attendance->index($request);
    }

    public function monthly(Request $request, WebAttendanceController $attendance)
    {
        $request->headers->set('Accept', 'application/json');

        return $attendance->monthly($request);
    }

    public function markAbsents(Request $request, WebAttendanceController $attendance)
    {
        $request->headers->set('Accept', 'application/json');

        return $attendance->markAbsents($request);
    }

    public function store(Request $request, WebAttendanceController $attendance)
    {
        $request->headers->set('Accept', 'application/json');

        return $attendance->store($request);
    }

    public function update(Request $request, Attendance $attendance, WebAttendanceController $controller)
    {
        $request->headers->set('Accept', 'application/json');

        return $controller->update($request, $attendance);
    }

    public function destroy(Request $request, Attendance $attendance, WebAttendanceController $controller)
    {
        $request->headers->set('Accept', 'application/json');

        return $controller->destroy($request, $attendance);
    }
}
