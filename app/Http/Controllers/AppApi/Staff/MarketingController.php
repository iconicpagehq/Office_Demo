<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\MarketingCampaignController;
use App\Http\Controllers\MarketingDashboardController;
use Illuminate\Http\Request;

class MarketingController extends BaseApiController
{
    public function dashboard(Request $request, MarketingDashboardController $controller)
    {
        return $controller->index($request);
    }

    public function campaigns(Request $request, MarketingCampaignController $controller)
    {
        return $controller->index($request);
    }
}
