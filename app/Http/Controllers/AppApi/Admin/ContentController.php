<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\ContentMedia;
use App\Models\ContentPost;
use App\Services\ContentCalendarService;
use App\Services\ContentMediaDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ContentController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    private const MEDIA_BASE = '/api/v1/admin/content/media';

    public function __construct(
        private readonly ContentCalendarService $calendarService,
        private readonly ContentMediaDeliveryService $mediaDelivery,
    ) {
    }

    public function index(Request $request)
    {
        $query = ContentPost::with(['brand', 'client', 'assignee', 'reviewer', 'media'])
            ->forUser($request->user());

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('post_type')) {
            $query->where('post_type', $request->query('post_type'));
        }

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->integer('brand_id'));
        }

        if ($request->filled('client_id')) {
            $query->where('client_id', $request->integer('client_id'));
        }

        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->integer('assigned_to'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('scheduled_at', '>=', $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('scheduled_at', '<=', $request->query('date_to'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('title', 'like', "%{$search}%")
                    ->orWhere('caption', 'like', "%{$search}%")
                    ->orWhere('hashtags', 'like', "%{$search}%");
            });
        }

        $posts = $query->latest('scheduled_at')->latest('id')->paginate($this->perPage($request));

        return $this->paginated(
            $posts,
            $posts->getCollection()->map(fn (ContentPost $post) => $this->contentPostPayload($post, self::MEDIA_BASE))->values()->all(),
            'Content posts loaded.'
        );
    }

    public function stats(Request $request)
    {
        $base = ContentPost::query()->forUser($request->user());

        return $this->sendResponse([
            'total' => (clone $base)->count(),
            'by_status' => collect(array_keys(ContentPost::STATUSES))->mapWithKeys(
                fn ($status) => [$status => (clone $base)->where('status', $status)->count()]
            ),
            'pending_review' => (clone $base)->where('status', 'pending_review')->count(),
            'scheduled_this_month' => (clone $base)
                ->where('status', 'scheduled')
                ->whereBetween('scheduled_at', [now()->startOfMonth(), now()->endOfMonth()])
                ->count(),
            'published_this_month' => (clone $base)
                ->where('status', 'published')
                ->whereBetween('published_at', [now()->startOfMonth(), now()->endOfMonth()])
                ->count(),
        ], 'Content statistics loaded.');
    }

    public function show(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $post->load([
            'brand',
            'client',
            'contentCreator',
            'assignee',
            'reviewer',
            'publisher',
            'media',
            'platformSchedules',
            'approvals.reviewer',
        ]);

        return $this->sendResponse($this->contentPostPayload($post, self::MEDIA_BASE), 'Content post loaded.');
    }

    public function store(Request $request)
    {
        $validated = $this->validatePost($request);
        $mediaFiles = $request->file('media', []);
        $platforms = $this->platformsFrom($request);

        $post = $this->calendarService->createPost($validated, $request->user(), $mediaFiles, $platforms);

        return $this->sendResponse(
            $this->contentPostPayload($post->load(['brand', 'client', 'assignee', 'reviewer', 'media']), self::MEDIA_BASE),
            'Content post created.',
            201
        );
    }

    public function update(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $validated = $this->validatePost($request, true);

        if ($request->has('platforms')) {
            $validated['platforms'] = $this->platformsFrom($request);
        }

        $post = $this->calendarService->updatePost($post, $validated, $request->user());

        return $this->sendResponse(
            $this->contentPostPayload($post->load(['brand', 'client', 'assignee', 'reviewer', 'media']), self::MEDIA_BASE),
            'Content post updated.'
        );
    }

    public function destroy(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $post->delete();

        return $this->sendResponse([], 'Content post deleted.');
    }

    public function uploadMedia(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $request->validate([
            'file' => 'required|file|max:51200|mimes:png,jpg,jpeg,webp,svg,gif,mp4,mov,avi,webm,pdf',
            'caption' => 'nullable|string|max:255',
        ]);

        $media = $this->calendarService->uploadMedia(
            $post,
            $request->file('file'),
            $request->user(),
            $request->input('caption'),
            $post->media()->count()
        );

        return $this->sendResponse($this->mediaPayload($media, self::MEDIA_BASE), 'Media uploaded.', 201);
    }

    public function deleteMedia(Request $request, ContentMedia $media)
    {
        $this->ensureMediaVisible($request, $media);

        $this->calendarService->deleteMedia($media, $request->user());

        return $this->sendResponse([], 'Media removed.');
    }

    public function previewMedia(Request $request, ContentMedia $media): Response
    {
        $this->ensureMediaVisible($request, $media);

        return $this->mediaDelivery->preview($media);
    }

    public function downloadMedia(Request $request, ContentMedia $media): Response
    {
        $this->ensureMediaVisible($request, $media);

        return $this->mediaDelivery->download($media);
    }

    public function submitReview(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        $post = $this->calendarService->submitForReview($post, $request->user(), $validated['notes'] ?? null);

        return $this->sendResponse($this->contentPostPayload($post->fresh(), self::MEDIA_BASE), 'Content submitted for review.');
    }

    public function decideReview(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $validated = $request->validate([
            'action' => 'required|in:approved,changes_requested',
            'comment' => 'nullable|string|max:2000',
        ]);

        $post = $this->calendarService->decideReview(
            $post,
            $request->user(),
            $validated['action'],
            $validated['comment'] ?? null
        );

        return $this->sendResponse(
            $this->contentPostPayload($post->fresh(), self::MEDIA_BASE),
            $validated['action'] === 'approved' ? 'Content approved.' : 'Changes requested.'
        );
    }

    public function publish(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $validated = $request->validate([
            'published_at' => 'nullable|date',
            'published_url' => 'nullable|url:http,https|max:255',
            'live_url' => 'nullable|url:http,https|max:255',
            'platform_urls' => 'nullable|array',
            'platform_urls.*' => 'nullable|url:http,https|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        $post = $this->calendarService->markPublished(
            $post,
            $request->user(),
            $validated['published_at'] ?? null,
            $validated['published_url'] ?? $validated['live_url'] ?? null,
            $validated['notes'] ?? null,
            $validated['platform_urls'] ?? []
        );

        return $this->sendResponse($this->contentPostPayload($post->fresh(), self::MEDIA_BASE), 'Content marked as published.');
    }

    public function fail(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $validated = $request->validate([
            'failure_reason' => 'required|string|max:1000',
            'notes' => 'nullable|string|max:1000',
        ]);

        $post = $this->calendarService->markFailed(
            $post,
            $request->user(),
            $validated['failure_reason'],
            $validated['notes'] ?? null
        );

        return $this->sendResponse($this->contentPostPayload($post->fresh(), self::MEDIA_BASE), 'Post marked as failed.');
    }

    public function reschedule(Request $request, ContentPost $post)
    {
        $this->ensureVisible($request, $post);

        $validated = $request->validate([
            'scheduled_at' => 'required|date',
        ]);

        $post = $this->calendarService->reschedulePost($post, $request->user(), $validated['scheduled_at']);

        return $this->sendResponse($this->contentPostPayload($post->fresh(), self::MEDIA_BASE), 'Post rescheduled.');
    }

    /**
     * Month / range view grouped by scheduled date, ready for an app calendar.
     */
    public function calendar(Request $request)
    {
        $validated = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : now()->startOfMonth();
        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : now()->endOfMonth();

        $posts = ContentPost::with(['brand', 'client', 'media'])
            ->forUser($request->user())
            ->whereBetween('scheduled_at', [$from, $to])
            ->orderBy('scheduled_at')
            ->get();

        $days = $posts
            ->groupBy(fn (ContentPost $post) => $post->scheduled_at?->format('Y-m-d') ?? 'unscheduled')
            ->map(fn ($items, $date) => [
                'date' => $date,
                'count' => $items->count(),
                'posts' => $items->map(fn (ContentPost $post) => $this->contentPostPayload($post, self::MEDIA_BASE))->values(),
            ])
            ->values();

        return $this->sendResponse([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total' => $posts->count(),
            'days' => $days,
        ], 'Content calendar loaded.');
    }

    private function validatePost(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes|required' : 'required';

        $validated = $request->validate([
            'brand_id' => "{$required}|exists:brands,id",
            'client_id' => 'nullable|exists:customers,id',
            'title' => "{$required}|string|max:255",
            'post_type' => ['nullable', Rule::in(array_keys(ContentPost::POST_TYPES))],
            'caption' => 'nullable|string|max:5000',
            'hashtags' => 'nullable|string|max:1000',
            'scheduled_at' => 'nullable|date',
            'timezone' => 'nullable|string|max:64',
            'content_creator_id' => 'nullable|exists:users,id',
            'assigned_to' => 'nullable|exists:users,id',
            'reviewer_id' => 'nullable|exists:users,id',
            'internal_notes' => 'nullable|string|max:5000',
            'approval_required' => 'nullable|boolean',
            'status' => ['nullable', Rule::in(array_keys(ContentPost::STATUSES))],
            'client_visible' => 'nullable|boolean',
            'media' => 'nullable|array|max:20',
            'media.*' => 'file|max:51200|mimes:png,jpg,jpeg,webp,svg,gif,mp4,mov,avi,webm,pdf',
            'platforms' => 'nullable|array|max:20',
            'platforms.*.platform' => 'required_with:platforms|string|max:50',
            'platforms.*.social_account_id' => 'nullable|exists:social_accounts,id',
            'platforms.*.custom_caption' => 'nullable|string|max:5000',
            'platforms.*.custom_hashtags' => 'nullable|string|max:1000',
        ]);

        unset($validated['media']);

        return $validated;
    }

    private function platformsFrom(Request $request): array
    {
        $platforms = $request->input('platforms', []);

        if (is_string($platforms)) {
            $decoded = json_decode($platforms, true);
            $platforms = is_array($decoded) ? $decoded : [];
        }

        return is_array($platforms) ? $platforms : [];
    }

    private function ensureVisible(Request $request, ContentPost $post): void
    {
        $visible = ContentPost::query()
            ->forUser($request->user())
            ->whereKey($post->getKey())
            ->exists();

        abort_unless($visible, 404);
    }

    private function ensureMediaVisible(Request $request, ContentMedia $media): void
    {
        $post = $media->post;

        abort_if($post === null, 404);

        $this->ensureVisible($request, $post);
    }
}