<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a client portal user to the onboarding stepper until the profile is
 * completed. Runs after EnsureClientPortalAccess, so only users with a live
 * portal membership ever reach the redirect.
 */
class EnsureClientOnboardingComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $profile = $request->user()?->clientProfile;

        if ($profile === null || $profile->completed_at === null) {
            return redirect()->route('portal.onboarding.show');
        }

        return $next($request);
    }
}
