<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Admin\LeaveController as AdminLeaveController;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\Employee\MyLeaveController;
use App\Models\LeaveRequest;
use Illuminate\Http\Request;

class LeaveController extends BaseApiController
{
    public function index(Request $request, MyLeaveController $myLeaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $myLeaves->index($request);
    }

    public function store(Request $request, MyLeaveController $myLeaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $myLeaves->store($request);
    }

    public function approvals(Request $request, AdminLeaveController $adminLeaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $adminLeaves->index($request);
    }

    public function approve(Request $request, LeaveRequest $leave, AdminLeaveController $adminLeaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $adminLeaves->approve($request, $leave);
    }

    public function reject(Request $request, LeaveRequest $leave, AdminLeaveController $adminLeaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $adminLeaves->reject($request, $leave);
    }
}
