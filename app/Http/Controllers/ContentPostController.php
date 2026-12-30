<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SerializesContent;
use App\Http\Requests\StoreContentPostRequest;
use App\Http\Requests\UpdateContentPostRequest;
use App\Models\Brand;
use App\Models\Project;
use App\Models\ContentMedia;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\ContentCalendarService;
use App\Services\ContentMediaDeliveryService;
use App\Services\ContentTaskIntegrationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ContentPostController extends Controller
{
    use SerializesContent;

    public function __construct(
        protected ContentCalendarService $calendarService,
        protected ContentTaskIntegrationService $taskIntegrationService,
        protected ContentMediaDeliveryService $mediaDelivery
    ) {}

    /**
     * Display content posts in list / table view.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', ContentPost::class);

        $query = ContentPost::query()
            ->with(['brand', 'client', 'assignee', 'media', 'platformSchedules'])
            ->forUser($request->user());

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->input('brand_id'));
        }

        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->input('assigned_to'));
        }

        if ($request->filled('post_type')) {
            $query->where('post_type', $request->input('post_type'));
        }

        if ($request->filled('search')) {
            $s = '%' . trim($request->input('search')) . '%';
            $query->where(function ($sq) use ($s) {
                $sq->where('title', 'like', $s)
                   ->orWhere('caption', 'like', $s)
                   ->orWhere('hashtags', 'like', $s);
            });
        }

        $posts = $query->latest('id')->paginate(15)->withQueryString();

        $brands = Brand::where('is_active', true)->orderBy('name')->get();
        $assignees = User::active()->where(function ($q) {
            $q->where('department', 'marketing')
              ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['marketing', 'marketing_manager']))
              ->orWhere('designation', 'like', '%marketing%');
        })->orderBy('name')->get();
        $employees = $assignees;

        $statuses = array_keys(ContentPost::STATUSES);
        $postTypes = array_keys(ContentPost::POST_TYPES);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'posts' => $posts->through(fn ($post) => $this->contentPostSummary($post)),
                'brands' => $brands->map(fn ($brand) => [
                    'id' => $brand->id,
                    'name' => $brand->name,
                    'primary_color' => $brand->primary_color,
                ])->values(),
                'assignees' => $employees->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                ])->values(),
                'statuses' => ContentPost::STATUSES,
                'post_types' => ContentPost::POST_TYPES,
                'abilities' => [
                    'create' => $request->user()->can('create', ContentPost::class),
                ],
            ]]);
        }

        return view('content.posts.index', compact('posts', 'brands', 'assignees', 'employees', 'statuses', 'postTypes'));
    }

    /**
     * Get marketing staff assignable by the given user.
     * Employees can only assign to fellow marketing employees/themselves, NOT to managers.
     */
    protected function getAssignableMarketingStaff(User $currentUser)
    {
        $marketingStaff = User::active()->where(function ($q) {
            $q->where('department', 'marketing')
              ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['marketing', 'marketing_manager']))
              ->orWhere('designation', 'like', '%marketing%');
        })->orderBy('name')->get();

        if (! $currentUser->isManager() && ! $currentUser->isAdmin()) {
            return $marketingStaff->filter(fn ($u) => ! $u->isManager() && ! $u->isAdmin())->values();
        }

        return $marketingStaff;
    }

    /**
     * Get marketing reviewers (managers/admins).
     */
    protected function getMarketingReviewers()
    {
        $reviewers = User::active()->where(function ($q) {
            $q->whereHas('roles', fn ($r) => $r->whereIn('name', ['admin', 'marketing_manager']))
              ->orWhere(function ($sq) {
                  $sq->where('department', 'marketing')
                     ->where('designation', 'like', '%manager%');
              });
        })->orderBy('name')->get();

        if ($reviewers->isEmpty()) {
            $reviewers = User::active()->where(function ($q) {
                $q->where('department', 'marketing')
                  ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['marketing_manager', 'admin']));
            })->orderBy('name')->get();
        }

        return $reviewers;
    }

    /**
     * Show the create post form.
     */
    public function create(Request $request)
    {
        $this->authorize('create', ContentPost::class);

        $brands = Brand::with(['socialAccounts', 'client'])->where('is_active', true)->orderBy('name')->get();
        $projects = Project::query()->where('status', '!=', 'archived')->orderBy('title')->get();
        $clients = Customer::orderBy('name')->get();

        $currentUser = $request->user();
        $employees = $this->getAssignableMarketingStaff($currentUser);
        $eligibleStaff = $employees;
        $reviewers = $this->getMarketingReviewers();

        $platforms = array_keys(SocialAccount::PLATFORMS);
        $postTypes = array_keys(ContentPost::POST_TYPES);
        $statuses = array_keys(ContentPost::STATUSES);

        $selectedBrandId = $request->input('brand_id');
        $selectedDate = $request->input('date');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => $this->contentFormMeta($brands, $employees, $reviewers, $clients, $projects) + [
                'selected_brand_id' => $selectedBrandId,
                'selected_date' => $selectedDate,
            ]]);
        }

        return view('content.posts.create', compact(
            'brands',
            'clients',
            'employees',
            'eligibleStaff',
            'reviewers',
            'platforms',
            'postTypes',
            'statuses',
            'selectedBrandId',
            'selectedDate'
        ));
    }

    /**
     * Store a newly created content post.
     */
    public function store(StoreContentPostRequest $request)
    {
        $validated = $request->validated();
        if (! $request->user()->can('share', ContentPost::class)) {
            unset($validated['client_visible']);
        }
        $mediaFiles = $request->file('media', []);
        $platforms = $request->input('platforms', []);

        $post = $this->calendarService->createPost($validated, $request->user(), $mediaFiles, $platforms);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Content post \"{$post->title}\" created successfully.",
                'data' => ['post' => $this->contentPostPayload($post)],
            ], 201);
        }

        return redirect()->route('content.posts.show', $post)
            ->with('success', "Content post \"{$post->title}\" created successfully.");
    }

    /**
     * Display a single content post.
     */
    public function show(ContentPost $post)
    {
        $this->authorize('view', $post);

        $post->loadMissing([
            'brand.socialAccounts',
            'client',
            'contentCreator',
            'assignee',
            'reviewer',
            'publisher',
            'media.uploader',
            'platformSchedules.socialAccount',
            'approvals.reviewer',
            'activityLogs.user',
            'tasks.assignee',
        ]);

        $currentUser = request()->user() ?? auth()->user();
        $employees = $currentUser ? $this->getAssignableMarketingStaff($currentUser) : User::active()->where('department', 'marketing')->get();
        $eligibleStaff = $employees;
        $workTypes = ContentTaskIntegrationService::WORK_TYPES;

        if (request()->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'post' => $this->contentPostPayload($post),
                'employees' => $employees->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'designation' => $user->designation,
                ])->values(),
                'work_types' => $workTypes,
            ]]);
        }

        return view('content.posts.show', compact('post', 'employees', 'eligibleStaff', 'workTypes'));
    }

    /**
     * Show the edit post form.
     */
    public function edit(ContentPost $post, Request $request)
    {
        $this->authorize('update', $post);

        $post->loadMissing(['brand.socialAccounts', 'client', 'platformSchedules']);

        $brands = Brand::with(['socialAccounts', 'client'])->where('is_active', true)->orderBy('name')->get();
        $projects = Project::query()->where('status', '!=', 'archived')->orderBy('title')->get();
        $clients = Customer::orderBy('name')->get();
        
        $currentUser = $request->user();
        $employees = $this->getAssignableMarketingStaff($currentUser);
        $eligibleStaff = $employees;
        $reviewers = $this->getMarketingReviewers();

        $platforms = array_keys(SocialAccount::PLATFORMS);
        $postTypes = array_keys(ContentPost::POST_TYPES);
        $statuses = array_keys(ContentPost::STATUSES);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => $this->contentFormMeta($brands, $employees, $reviewers, $clients) + [
                'post' => $this->contentPostPayload($post),
            ]]);
        }

        return view('content.posts.edit', compact(
            'post',
            'brands',
            'clients',
            'employees',
            'eligibleStaff',
            'reviewers',
            'platforms',
            'postTypes',
            'statuses'
        ));
    }

    /**
     * Update an existing content post.
     */
    public function update(UpdateContentPostRequest $request, ContentPost $post)
    {
        $validated = $request->validated();
        if (! $request->user()->can('share', ContentPost::class)) {
            unset($validated['client_visible']);
        }

        $this->calendarService->updatePost($post, $validated, $request->user());

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Post \"{$post->title}\" updated successfully.",
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->route('content.posts.show', $post)
            ->with('success', "Post \"{$post->title}\" updated successfully.");
    }

    /**
     * Delete / Cancel a post.
     */
    public function destroy(ContentPost $post)
    {
        $this->authorize('delete', $post);

        $title = $post->title;
        $post->delete();

        if (request()->wantsJson()) {
            return response()->json(['success' => true, 'message' => "Post \"{$title}\" has been deleted."]);
        }

        return redirect()->route('content.posts.index')
            ->with('success', "Post \"{$title}\" has been deleted.");
    }

    /**
     * Reschedule date and time (API / Quick action).
     */
    public function reschedule(Request $request, ContentPost $post)
    {
        $this->authorize('schedule', $post);

        $scheduledAt = $request->input('scheduled_at') ?? (
            $request->input('scheduled_date') ? ($request->input('scheduled_date') . ' ' . ($request->input('scheduled_time') ?? '12:00:00')) : null
        );

        if (! $scheduledAt) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Scheduled date is required.'], 422);
            }
            return redirect()->back()->withErrors(['scheduled_at' => 'Scheduled date is required.']);
        }

        $this->calendarService->reschedulePost($post, $request->user(), $scheduledAt);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Post rescheduled successfully.',
                'scheduled_at' => $post->scheduled_at->toIso8601String(),
            ]);
        }

        return redirect()->back()->with('success', "Post rescheduled to {$post->scheduled_at->format('d M Y, h:i A')}.");
    }

    /**
     * Save or clear the public Google Drive link for the post creative.
     */
    public function updateDriveLink(Request $request, ContentPost $post)
    {
        $this->authorize('update', $post);

        $validated = $request->validate([
            'drive_link' => ['nullable', 'url', 'max:2048'],
        ]);

        $link = filled($validated['drive_link'] ?? null) ? trim($validated['drive_link']) : null;
        if ($post->brand) {
            $post->brand->update(['drive_link' => $link]);
        }
        $post->update(['drive_link' => $link]);

        $message = $link ? 'Project Google Drive link saved.' : 'Project Google Drive link removed.';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->route('content.posts.show', $post)->with('success', $message);
    }

    /**
     * Upload an additional media asset.
     */
    public function uploadMedia(Request $request, ContentPost $post)
    {
        $this->authorize('update', $post);

        $request->validate([
            'file'    => 'required|file|max:51200|mimes:png,jpg,jpeg,webp,svg,gif,mp4,mov,avi,webm,pdf',
            'caption' => 'nullable|string|max:255',
        ]);

        $this->calendarService->uploadMedia(
            $post,
            $request->file('file'),
            $request->user(),
            $request->input('caption'),
            $post->media()->count()
        );

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Media file uploaded successfully.',
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->route('content.posts.show', $post)->with('success', 'Media file uploaded successfully.');
    }

    /**
     * Delete an attached media asset.
     */
    public function deleteMedia(ContentPost $post, ContentMedia $media)
    {
        $this->authorize('update', $post);

        if ((int) $media->content_post_id !== (int) $post->id) {
            abort(404);
        }

        $this->calendarService->deleteMedia($media, auth()->user());

        if (request()->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Media file removed.',
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->route('content.posts.show', $post)->with('success', 'Media file removed.');
    }

    public function previewMedia(ContentPost $post, ContentMedia $media): Response
    {
        $this->authorize('view', $post);

        if ((int) $media->content_post_id !== (int) $post->id) {
            abort(404);
        }

        return $this->mediaDelivery->preview($media);
    }

    public function downloadMedia(ContentPost $post, ContentMedia $media): Response
    {
        $this->authorize('view', $post);

        if ((int) $media->content_post_id !== (int) $post->id) {
            abort(404);
        }

        return $this->mediaDelivery->download($media);
    }

    /**
     * Submit content for approval.
     */
    public function submitReview(Request $request, ContentPost $post)
    {
        $this->authorize('submitReview', $post);

        $this->calendarService->submitForReview($post, $request->user(), $request->input('notes'));

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Content submitted for review.',
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->route('content.posts.show', $post)
            ->with('success', 'Content submitted for review.');
    }

    /**
     * Reviewer decision (Approve or Request Changes).
     */
    public function decideReview(Request $request, ContentPost $post)
    {
        $this->authorize('review', $post);

        $action = $request->input('action') ?? $request->input('decision');
        $comment = $request->input('comment') ?? $request->input('comments');

        if (! in_array($action, ['approved', 'changes_requested'], true)) {
            return redirect()->back()->withErrors(['action' => 'Invalid review decision.']);
        }

        $this->calendarService->decideReview(
            $post,
            $request->user(),
            $action,
            $comment
        );

        $actionText = $action === 'approved' ? 'approved' : 'returned for changes';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Content has been {$actionText}.",
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->route('content.posts.show', $post)
            ->with('success', "Content has been {$actionText}.");
    }

    /**
     * Mark content as published.
     */
    public function publish(Request $request, ContentPost $post)
    {
        $this->authorize('publish', $post);

        $scheduleIds = $post->platformSchedules()->pluck('id')->all();
        $rules = [
            'published_at'    => 'nullable|date',
            'published_url'   => 'nullable|url:http,https|max:255',
            'live_url'        => 'nullable|url:http,https|max:255',
            'platform_urls'   => 'nullable|array',
            'platform_urls.*' => 'nullable|url:http,https|max:255',
            'notes'           => 'nullable|string|max:1000',
        ];
        if (! empty($scheduleIds)) {
            $isAlreadyLive = $post->status === 'published';
            $rules['platform_urls'] = $isAlreadyLive ? 'nullable|array' : 'required|array';
            foreach ($scheduleIds as $scheduleId) {
                $rules["platform_urls.{$scheduleId}"] = ($isAlreadyLive ? 'nullable' : 'required') . '|url:http,https|max:255';
            }
        } elseif (! $request->filled('published_url') && ! $request->filled('live_url')) {
            $rules['live_url'] = 'required|url:http,https|max:255';
        }
        $request->validate($rules);

        $publishedUrl = $request->input('published_url') ?? $request->input('live_url');

        $this->calendarService->markPublished(
            $post,
            $request->user(),
            $request->input('published_at'),
            $publishedUrl,
            $request->input('notes'),
            (array) $request->input('platform_urls', [])
        );

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Post marked as published successfully.',
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->back()
            ->with('success', "Post marked as published successfully.");
    }

    /**
     * Mark content as failed.
     */
    public function fail(Request $request, ContentPost $post)
    {
        $this->authorize('publish', $post);

        $request->validate([
            'failure_reason' => 'required|string|max:1000',
            'notes'          => 'nullable|string|max:1000',
        ]);

        $this->calendarService->markFailed(
            $post,
            $request->user(),
            $request->input('failure_reason'),
            $request->input('notes')
        );

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Post has been flagged as failed.',
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->back()
            ->with('warning', "Post has been flagged as failed.");
    }

    /**
     * Create and link a real Task from the Task Management Module.
     */
    public function createLinkedTask(Request $request, ContentPost $post)
    {
        $this->authorize('update', $post);

        $validated = $request->validate([
            'content_task_type' => 'required|string|in:' . implode(',', array_keys(ContentTaskIntegrationService::WORK_TYPES)),
            'title'             => 'nullable|string|max:150',
            'assigned_to'       => 'required|exists:users,id',
            'due_date'          => 'nullable|date',
            'priority'          => 'required|in:low,medium,high,urgent,critical',
            'description'       => 'nullable|string|max:1000',
            'expected_outcomes' => 'nullable|string|max:1000',
            'review_required'   => 'nullable|boolean',
        ]);

        $target = User::find($validated['assigned_to']);
        if ($target) {
            $isMarketing = strtolower((string) $target->department) === 'marketing'
                || $target->hasRole('marketing')
                || $target->hasRole('marketing_manager')
                || str_contains(strtolower((string) $target->designation), 'marketing');

            if (! $isMarketing) {
                return back()->withErrors(['assigned_to' => 'The assigned employee must belong to the Marketing department.']);
            }

            if (! $request->user()->isManager() && ! $request->user()->isAdmin()) {
                if ($target->isManager() || $target->isAdmin()) {
                    return back()->withErrors(['assigned_to' => 'Employees cannot assign tasks to managers. Please assign to yourself or a fellow team member.']);
                }
            }
        }

        $task = $this->taskIntegrationService->createLinkedTask($post, $request->user(), $validated);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Linked task \"{$task->title}\" created successfully in Task Pool.",
                'data' => ['post' => $this->contentPostPayload($post->fresh())],
            ]);
        }

        return redirect()->route('content.posts.show', $post)
            ->with('success', "Linked task \"{$task->title}\" created successfully in Task Pool.");
    }
}
