<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Services\ClientPortalQueryService;
use App\Services\ContentMediaDeliveryService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MediaController extends Controller
{
    public function show(
        Request $request,
        int $media,
        ClientPortalQueryService $portal,
        ContentMediaDeliveryService $delivery
    ): Response {
        return $delivery->preview($portal->findMedia($request->user(), $media));
    }

    public function download(
        Request $request,
        int $media,
        ClientPortalQueryService $portal,
        ContentMediaDeliveryService $delivery
    ): Response {
        return $delivery->download($portal->findMedia($request->user(), $media));
    }
}
