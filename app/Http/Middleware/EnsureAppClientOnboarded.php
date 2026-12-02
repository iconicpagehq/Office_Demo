<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks client data endpoints until the onboarding questionnaire is done.
 * The app reads `code: ONBOARDING_REQUIRED` and routes to the onboarding flow.
 */
class EnsureAppClientOnboarded
{
    public function handle(Request $request, Closure $next): Response
    {
        $profile = $request->user()?->clientProfile;

        if ($profile === null || $profile->completed_at === null) {
            return new JsonResponse([
                'success' => false,
                'message' => 'Complete your client profile to continue.',
                'code' => 'ONBOARDING_REQUIRED',
                'data' => ['onboarding_complete' => false],
            ], 403);
        }

        return $next($request);
    }
}