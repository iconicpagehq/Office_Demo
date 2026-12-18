<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\Api\DashboardController as SpaDashboardController;
use Illuminate\Http\Request;

class DashboardController extends BaseApiController
{
    public function index(Request $request, SpaDashboardController $dashboard)
    {
        return $dashboard->index($request);
    }

    public function breakdown(Request $request, SpaDashboardController $dashboard)
    {
        return $dashboard->breakdown($request);
    }
}
