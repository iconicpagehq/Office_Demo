<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__ . '/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->validateCsrfTokens(except: [
            'attendance/tab-close-logout',
            // Signing out must always work, even from a stale tab whose token
            // no longer matches the regenerated session (otherwise: 419).
            'logout',
            'portal/logout',
        ]);

        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            // Blocks deactivated users on every authenticated route.
            'active' => \App\Http\Middleware\EnsureUserIsActive::class,
            'staff' => \App\Http\Middleware\EnsureUserIsStaff::class,
            'client_portal' => \App\Http\Middleware\EnsureClientPortalAccess::class,
            'client_onboarding' => \App\Http\Middleware\EnsureClientOnboardingComplete::class,
            // JSON-safe equivalents for the Android app API.
            'app_client' => \App\Http\Middleware\EnsureAppClientAccess::class,
            'app_client_onboarded' => \App\Http\Middleware\EnsureAppClientOnboarded::class,
            'app_envelope' => \App\Http\Middleware\AppEnvelope::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            // Second layer behind lead email: stays enforced even if the
            // permission is granted to a non-sales role from the Roles screen.
            'sales_only' => \App\Http\Middleware\EnsureSalesOnly::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        /*
         | AJAX / JSON clients must receive a JSON 403 rather than the HTML
         | error page. Registered before the render callback so it wins.
         */
        $exceptions->render(function (\Illuminate\Auth\Access\AuthorizationException $e, $request) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'message' => $e->getMessage() ?: 'This action is unauthorized.',
                ], 403);
            }

            return null;
        });
    })->create();
