<?php

namespace App\Http\Middleware;

use App\Services\ClientPortalAccessService;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EnsureClientPortalAccess
{
    public function __construct(private readonly ClientPortalAccessService $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $this->access->canAccess($user)) {
            try {
                $response = $next($request);
            } catch (HttpExceptionInterface|ModelNotFoundException $exception) {
                $response = app(ExceptionHandler::class)->render($request, $exception);
            }
        } else {
            $response = app(ExceptionHandler::class)->render($request, new NotFoundHttpException());
        }

        $response->headers->set('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
