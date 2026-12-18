<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AttendancePunchController;
use App\Http\Controllers\Employee\MyAttendanceController;
use Illuminate\Http\Request;

class AttendanceController extends BaseApiController
{
    public function status(Request $request, AttendancePunchController $punch)
    {
        return $punch->status($request);
    }

    public function punchIn(Request $request, AttendancePunchController $punch)
    {
        $request->headers->set('Accept', 'application/json');

        return $punch->punchIn($request);
    }

    public function punchOut(Request $request, AttendancePunchController $punch)
    {
        $request->headers->set('Accept', 'application/json');

        return $punch->punchOut($request);
    }

    public function heartbeat(Request $request, AttendancePunchController $punch)
    {
        $response = $punch->heartbeat($request);
        $payload = $response->getData(true);

        return $this->sendResponse($payload, 'Heartbeat recorded.');
    }

    public function history(Request $request, MyAttendanceController $myAttendance)
    {
        $request->headers->set('Accept', 'application/json');

        return $myAttendance->index($request);
    }
}
