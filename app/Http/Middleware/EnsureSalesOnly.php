<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lead email belongs to the sales team.
 *
 * This is the second layer, deliberately not replaceable by a permission tick:
 * the Roles screen can hand `email_marketing.send` to any department, and this
 * middleware still refuses. It mirrors the module check in
 * App\Support\Navigation::can(), which is what hides the nav item and the
 * button — a hidden link is not a restriction on its own.
 */
class EnsureSalesOnly
{
    private const MESSAGE = 'Lead email is restricted to the sales team.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Admins must pass even though isSales() is false for them: Gate::before
        // does not apply to route middleware, so isAdmin() has to be spelled out.
        if (! $user || (! $user->isAdmin() && ! $user->isSales())) {
            abort(403, self::MESSAGE);
        }

        return $next($request);
    }
}
