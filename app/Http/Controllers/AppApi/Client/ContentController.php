<?php

namespace App\Http\Controllers\AppApi\Client;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\ContentPost;
use App\Services\ClientPortalQueryService;
use App\Services\ContentMediaDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ContentController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    private const MEDIA_BASE = '/api/v1/client/media';

    public function index(Request $request, ClientPortalQueryService $portal)
    {
        $validated = $request->validate([
            'customer' => 'nullable',
            'search' => 'nullable|string|max:100',
            'platform' => 'nullable|string|max:50',
            'status' => ['nullable', Rule::in(['scheduled', 'published'])],
            'sort' => 'nullable|in:newest,oldest',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $user = $request->user();
        $customerId = $portal->resolveCustomerId($user, $validated['customer'] ?? null);

        $posts = $portal->socialPosts($user, $customerId, $validated)
            ->paginate($this->perPage($request));

        return $this->paginated(
            $posts,
            $posts->getCollection()->map(fn (ContentPost $post) => $this->contentPostPayload($post, self::MEDIA_BASE))->values()->all(),
            'Content posts loaded.'
        );
    }

    public function show(Request $request, int $post, ClientPortalQueryService $portal)
    {
        $record = $portal->findSocialPost($request->user(), $post)->load([
            'customer:id,name',
            'brand:id,name,color',
            'media',
            'platformSchedules',
        ]);

        return $this->sendResponse($this->contentPostPayload($record, self::MEDIA_BASE), 'Content post loaded.');
    }

    public function previewMedia(
        Request $request,
        int $media,
        ClientPortalQueryService $portal,
        ContentMediaDeliveryService $delivery
    ): Response {
        return $delivery->preview($portal->findMedia($request->user(), $media));
    }

    public function downloadMedia(
        Request $request,
        int $media,
        ClientPortalQueryService $portal,
        ContentMediaDeliveryService $delivery
    ): Response {
        return $delivery->download($portal->findMedia($request->user(), $media));
    }
}