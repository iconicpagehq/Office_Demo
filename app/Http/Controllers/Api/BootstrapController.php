<?php

namespace App\Http\Controllers\Api;

use App\Support\SpaContext;
use Illuminate\Http\Request;

class BootstrapController extends BaseApiController
{
    /**
     * Everything the SPA shell needs: profile, navigation, urls, badges.
     */
    public function index(Request $request)
    {
        return $this->sendResponse(SpaContext::for($request->user()), 'Bootstrap loaded.');
    }
}