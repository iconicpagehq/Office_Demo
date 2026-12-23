<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Admin\LeaveController as WebLeaveController;
use App\Http\Controllers\Api\BaseApiController;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveType;
use Illuminate\Http\Request;

class LeaveController extends BaseApiController
{
    public function index(Request $request, WebLeaveController $leaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $leaves->index($request);
    }

    public function balances(Request $request, WebLeaveController $leaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $leaves->balances($request);
    }

    public function updateBalance(Request $request, EmployeeLeaveBalance $balance, WebLeaveController $leaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $leaves->updateBalance($request, $balance);
    }

    public function types(Request $request, WebLeaveController $leaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $leaves->types($request);
    }

    public function storeType(Request $request, WebLeaveController $leaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $leaves->storeType($request);
    }

    public function updateType(Request $request, LeaveType $type, WebLeaveController $leaves)
    {
        $request->headers->set('Accept', 'application/json');

        return $leaves->updateType($request, $type);
    }
}
