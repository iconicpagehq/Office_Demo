<?php

namespace App\Http\Middleware;

use App\Services\ClientPortalAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsStaff
{
    public function __construct(private readonly ClientPortalAccessService $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $this->access->isClientReportingUser($user)) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'This account must use the client portal.',
                ], 403);
            }

            return redirect()->route(
                $this->access->canAccess($user) ? 'portal.dashboard' : 'portal.login'
            );
        }

        return $next($request);
    }
}
