<?php

namespace App\Http\Middleware;

use App\Services\ClientPortalAccessService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON-safe gate for client (client_reporting) users on the mobile API.
 *
 * The web portal middleware renders an HTML 404 for a client who lost access;
 * the Android app needs a machine-readable 403 instead.
 */
class EnsureAppClientAccess
{
    public function __construct(private readonly ClientPortalAccessService $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $this->access->canAccess($user)) {
            return new JsonResponse([
                'success' => false,
                'message' => 'This account does not have client portal access.',
                'code' => 'CLIENT_ACCESS_DENIED',
            ], 403);
        }

        return $next($request);
    }
}