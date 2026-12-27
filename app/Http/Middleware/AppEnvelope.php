<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the mobile API reuse the web app's controllers.
 *
 * Those controllers already hold the rules (validation, policies, send logic) but
 * answer the React SPA in several different shapes. This rewrites each JSON reply
 * into the one envelope the Android app parses: { success, data, message }, with
 * every paginator as { items, pagination }. File downloads pass through untouched.
 */
class AppEnvelope
{
    public function handle(Request $request, Closure $next): Response
    {
        // The web controllers redirect unless the caller asks for JSON.
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);

        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $body = (array) $response->getData(true);
        $status = $response->getStatusCode();

        if ($status >= 400 || ($body['success'] ?? true) === false) {
            $out = [
                'success' => false,
                'message' => $body['message'] ?? $body['error'] ?? 'Request failed.',
            ];

            foreach (['errors', 'unresolved', 'data', 'code'] as $key) {
                if (! empty($body[$key])) {
                    $out[$key] = $body[$key];
                }
            }

            // A controller that says "no" with a 200 would read as success to Retrofit.
            return $response->setStatusCode($status >= 400 ? $status : 422)->setData($out);
        }

        $message = $body['message'] ?? 'OK';
        $warning = $body['warning'] ?? null;
        unset($body['success'], $body['message'], $body['warning']);

        if (array_key_exists('data', $body) && ! $this->isPaginator($body)) {
            $data = $body['data'];
            unset($body['data']);
            $extras = $body;
        } else {
            $data = $body;
            $extras = [];
        }

        $data = $this->shape($data);

        if ($extras !== []) {
            $data = is_array($data) && ! array_is_list($data)
                ? $data + $extras
                : ($data === null || $data === [] ? $extras : ['items' => $data] + $extras);
        }

        if (is_array($data)) {
            // Web page URLs mean nothing to the app.
            unset($data['redirect']);
        }

        $out = ['success' => true, 'data' => $data, 'message' => $message];

        if ($warning === true) {
            $out['warning'] = true;
        }

        return $response->setData($out);
    }

    /** Paginators are rewritten at the top level and one level down. */
    private function shape(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        if ($this->isPaginator($data)) {
            return $this->page($data);
        }

        foreach ($data as $key => $value) {
            if (is_array($value) && $this->isPaginator($value)) {
                $data[$key] = $this->page($value);
            }
        }

        return $data;
    }

    private function isPaginator(array $value): bool
    {
        return isset($value['data']) && is_array($value['data'])
            && (isset($value['current_page']) || isset($value['meta']['current_page']));
    }

    private function page(array $paginator): array
    {
        $meta = isset($paginator['meta']['current_page']) ? $paginator['meta'] : $paginator;

        return [
            'items' => $paginator['data'],
            'pagination' => [
                'current_page' => (int) $meta['current_page'],
                'per_page' => (int) ($meta['per_page'] ?? count($paginator['data'])),
                'total' => (int) ($meta['total'] ?? count($paginator['data'])),
                'last_page' => (int) ($meta['last_page'] ?? 1),
                'has_more' => (int) $meta['current_page'] < (int) ($meta['last_page'] ?? 1),
            ],
        ];
    }
}
