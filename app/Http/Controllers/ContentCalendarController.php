<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SerializesContent;
use App\Models\Brand;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\ContentCalendarService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ContentCalendarController extends Controller
{
    use SerializesContent;

    public function __construct(
        protected ContentCalendarService $calendarService
    ) {}

    /**
     * Display the main Content Calendar interface (Month, Week, Day).
     */
    public function calendar(Request $request)
    {
        $this->authorize('viewAny', ContentPost::class);

        $user = $request->user();

        // Selected viewing date / navigation
        $currentDate = $request->filled('date') ? Carbon::parse($request->input('date')) : Carbon::today();
        $view = $request->input('view', 'month'); // month, week, day

        if (! in_array($view, ['month', 'week', 'day'], true)) {
            $view = 'month';
        }

        // Dropdown filter options
        $brands = Brand::where('is_active', true)->orderBy('name')->get();
        $clients = Customer::orderBy('company')->get();
        $assignees = User::active()->where(function ($q) {
            $q->where('department', 'marketing')
              ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['marketing', 'marketing_manager']))
              ->orWhere('designation', 'like', '%marketing%');
        })->orderBy('name')->get();

        $platforms = SocialAccount::PLATFORMS;
        $statuses = ContentPost::STATUSES;

        $employees = $assignees;

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'date' => $currentDate->toDateString(),
                'view' => $view,
                'brands' => $brands->map(fn ($brand) => [
                    'id' => $brand->id,
                    'name' => $brand->name,
                    'primary_color' => $brand->primary_color,
                ])->values(),
                'clients' => $clients->map(fn ($client) => [
                    'id' => $client->id,
                    'name' => $client->name,
                    'company' => $client->company,
                ])->values(),
                'assignees' => $assignees->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                ])->values(),
                'platforms' => $platforms,
                'statuses' => $statuses,
                'abilities' => [
                    'create' => $request->user()->can('create', ContentPost::class),
                ],
            ]]);
        }

        return view('content.calendar', compact(
            'currentDate',
            'view',
            'brands',
            'clients',
            'assignees',
            'employees',
            'platforms',
            'statuses'
        ));
    }

    /**
     * JSON feed for calendar events with filtering.
     */
    public function feed(Request $request)
    {
        $this->authorize('viewAny', ContentPost::class);

        $start = $request->filled('start') ? Carbon::parse($request->input('start'))->startOfDay() : Carbon::now()->startOfMonth()->subDays(7);
        $end = $request->filled('end') ? Carbon::parse($request->input('end'))->endOfDay() : Carbon::now()->endOfMonth()->addDays(7);

        $filters = $request->only(['client_id', 'brand_id', 'assigned_to', 'status', 'platform', 'search']);

        $events = $this->calendarService->getCalendarFeed($request->user(), $start, $end, $filters);

        return response()->json($events);
    }

    /**
     * Marketing Content Dashboard.
     */
    public function dashboard(Request $request)
    {
        $this->authorize('viewAny', ContentPost::class);

        $stats = $this->calendarService->getDashboardStats($request->user());
        $todayPosts = $stats['today_posts'] ?? collect();
        $upcomingPosts = $stats['upcoming_posts'] ?? collect();
        $pendingApprovals = $stats['pending_approvals'] ?? collect();
        $recentActivities = $stats['recent_activity'] ?? collect();
        $brandStats = Brand::where('is_active', true)->withCount(['socialAccounts', 'contentPosts'])->limit(6)->get();

        $platformList = [];
        foreach (($stats['platform_counts'] ?? []) as $plat => $cnt) {
            $platformList[] = (object) ['platform' => $plat, 'count' => $cnt];
        }
        $platformStats = collect($platformList);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'stats' => [
                    'total_posts' => $stats['total_posts'] ?? 0,
                    'planned' => $stats['planned'] ?? 0,
                    'in_creation' => $stats['in_creation'] ?? 0,
                    'pending_review' => $stats['pending_review'] ?? 0,
                    'plans_awaiting_client' => \App\Models\ContentMonthlyPlan::where('status', 'sent')->count(),
                    'plans_with_changes' => \App\Models\ContentMonthlyPlan::where('status', 'changes_requested')->count(),
                    'approved' => $stats['approved'] ?? 0,
                    'scheduled' => $stats['scheduled'] ?? 0,
                    'published' => $stats['published'] ?? 0,
                    'missed' => $stats['missed'] ?? 0,
                    'failed' => $stats['failed'] ?? 0,
                ],
                'today_posts' => $todayPosts->map(fn ($post) => $this->contentPostSummary($post))->values(),
                'upcoming_posts' => $upcomingPosts->map(fn ($post) => $this->contentPostSummary($post))->values(),
                'pending_approvals' => $pendingApprovals->map(fn ($post) => $this->contentPostSummary($post))->values(),
                'recent_activity' => $recentActivities->map(fn ($log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'description' => $log->description,
                    'created_at' => optional($log->created_at)->toIso8601String(),
                    'user' => $log->user ? ['id' => $log->user->id, 'name' => $log->user->name] : null,
                    'post' => $log->post ? [
                        'id' => $log->post->id,
                        'title' => $log->post->title,
                        'brand_name' => $log->post->brand?->name,
                    ] : null,
                ])->values(),
                'brand_stats' => $brandStats->map(fn ($brand) => $this->contentBrandPayload($brand))->values(),
                'platform_stats' => $platformStats->values(),
            ]]);
        }

        return view('content.dashboard', compact(
            'stats',
            'todayPosts',
            'upcomingPosts',
            'pendingApprovals',
            'recentActivities',
            'brandStats',
            'platformStats'
        ));
    }

    /**
     * Manual Publishing Queue.
     */
    public function queue(Request $request)
    {
        $this->authorize('viewAny', ContentPost::class);

        $query = ContentPost::query()
            ->with(['brand', 'client', 'assignee', 'media', 'platformSchedules.socialAccount'])
            // Whoever publishes needs the whole day's list, not only their own posts.
            ->when(! $request->user()->can('content.publish'), fn ($q) => $q->forUser($request->user()))
            ->whereIn('status', ['approved', 'scheduled']);

        // Due today includes anything overdue.
        if ($request->input('due') === 'today') {
            $query->whereNotNull('scheduled_at')->where('scheduled_at', '<=', now()->endOfDay());
        }

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->input('brand_id'));
        }

        if ($request->filled('platform')) {
            $query->whereHas('platformSchedules', fn ($sq) => $sq->where('platform', $request->input('platform')));
        }

        $posts = $query->orderByRaw('scheduled_at IS NULL, scheduled_at ASC')->paginate(12)->withQueryString();

        $brands = Brand::where('is_active', true)->orderBy('name')->get();
        $platforms = SocialAccount::PLATFORMS;

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'posts' => $posts->through(fn ($post) => $this->contentPostSummary($post)),
                'brands' => $brands->map(fn ($brand) => [
                    'id' => $brand->id,
                    'name' => $brand->name,
                    'primary_color' => $brand->primary_color,
                ])->values(),
                'platforms' => $platforms,
            ]]);
        }

        return view('content.queue', compact('posts', 'brands', 'platforms'));
    }
}
