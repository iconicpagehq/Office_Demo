<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\ContentMonthlyPlan;
use App\Models\ContentPost;
use App\Models\SocialAccount;
use App\Services\ContentCalendarService;
use App\Services\ContentMonthlyPlanService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Staff side of monthly client approval. */
class ContentMonthlyPlanController extends Controller
{
    public function index(Request $request, ContentMonthlyPlanService $plans)
    {
        $this->authorize('viewAny', ContentPost::class);
        $month = $this->month($request);

        $sent = ContentMonthlyPlan::whereDate('month', $month)->get()->keyBy('brand_id');

        $rows = Brand::with('client:id,name')
            ->where('is_active', true)
            ->whereNotNull('customer_id')
            ->orderBy('name')
            ->get()
            ->map(function (Brand $brand) use ($month, $plans, $sent) {
                $plan = $sent->get($brand->id);
                $posts = $plans->monthPosts($brand, $month)->with('approvals')->orderBy('scheduled_at')->get();
                $inPlan = $plan ? $posts->where('monthly_plan_id', $plan->id) : collect();

                return [
                    'brand' => ['id' => $brand->id, 'name' => $brand->name],
                    'client' => $brand->client?->name,
                    'total' => $posts->count(),
                    'ready' => $plans->sendable($brand, $month)->where(fn ($q) => $q->whereNull('monthly_plan_id')->orWhere('status', '!=', 'pending_review'))->count(),
                    'unfinished' => $posts->whereIn('status', ['idea', 'in_creation'])->count(),
                    'plan' => $plan ? [
                        'id' => $plan->id,
                        'status' => $plan->status,
                        'sent_at' => $plan->sent_at?->toIso8601String(),
                        'client_note' => $plan->client_note,
                        'awaiting' => $inPlan->where('status', 'pending_review')->count(),
                        'flagged' => $inPlan->where('status', 'changes_requested')->map(fn (ContentPost $post) => [
                            'id' => $post->id,
                            'title' => $post->title,
                            'comment' => $post->approvals->firstWhere('action', 'changes_requested')?->comment,
                        ])->values(),
                    ] : null,
                ];
            })
            ->filter(fn (array $row) => $row['total'] > 0 || $row['plan'])
            ->values();

        return response()->json(['success' => true, 'data' => [
            'month' => $month->format('Y-m'),
            'rows' => $rows,
            'can_send' => $this->canSend($request),
            'brands' => Brand::where('is_active', true)->whereNotNull('customer_id')->orderBy('name')->get(['id', 'name']),
        ]]);
    }

    /** One brand's month as rows, the way the team keeps it in a spreadsheet. */
    public function sheet(Request $request, ContentMonthlyPlanService $plans)
    {
        $this->authorize('viewAny', ContentPost::class);
        $request->validate(['brand_id' => 'required|integer|exists:brands,id']);
        $brand = Brand::findOrFail($request->integer('brand_id'));

        $rows = $plans->monthPosts($brand, $this->month($request))
            ->with(['platformSchedules', 'approvals'])
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get()
            ->map(fn (ContentPost $post) => [
                'id' => $post->id,
                'date' => $post->scheduled_at->toDateString(),
                'title' => $post->title,
                'caption' => $post->caption,
                'hashtags' => $post->hashtags,
                'internal_notes' => $post->internal_notes,
                'change_comment' => $post->status === 'changes_requested'
                    ? $post->approvals->where('action', 'changes_requested')->sortByDesc('id')->first()?->comment
                    : null,
                'drive_link' => $post->drive_link,
                'published_url' => $post->published_url,
                'post_type' => $post->post_type,
                'status' => $post->status,
                'platforms' => $post->platformSchedules->pluck('platform')->unique()->values(),
                'platform_schedules' => $post->platformSchedules->map(fn ($s) => [
                    'id' => $s->id,
                    'platform' => $s->platform,
                    'published_url' => $s->published_url,
                ])->values(),
            ]);

        return response()->json(['success' => true, 'data' => ['rows' => $rows]]);
    }

    /** Adds the new rows as planned posts and records links typed against existing ones. */
    public function saveSheet(Request $request, ContentMonthlyPlanService $plans, ContentCalendarService $calendar)
    {
        $validated = $request->validate([
            'brand_id' => 'required|integer|exists:brands,id',
            'month' => 'required|date_format:Y-m',
            'rows' => 'required|array|min:1|max:100',
            'rows.*.id' => 'nullable|integer',
            'rows.*.date' => 'required_without:rows.*.id|nullable|date_format:Y-m-d',
            'rows.*.title' => 'required_without:rows.*.id|nullable|string|max:200',
            'rows.*.drive_link' => 'nullable|url:http,https|max:2048',
            'rows.*.post_type' => ['nullable', Rule::in(array_keys(ContentPost::POST_TYPES))],
            'rows.*.platforms' => 'nullable|array',
            'rows.*.platforms.*' => [Rule::in(array_keys(SocialAccount::PLATFORMS))],
        ]);

        $brand = Brand::findOrFail($validated['brand_id']);
        abort_unless($brand->customer_id, 422, 'This brand has no client.');
        $month = $this->month($request);
        $user = $request->user();

        [$added, $linked] = DB::transaction(function () use ($validated, $brand, $month, $user, $plans, $calendar) {
            $added = $linked = 0;
            foreach ($validated['rows'] as $index => $row) {
                $link = trim((string) ($row['drive_link'] ?? '')) ?: null;

                if (! empty($row['id'])) {
                    $post = $plans->monthPosts($brand, $month)->findOrFail($row['id']);
                    if (! array_key_exists('drive_link', $row) || $link === $post->drive_link) {
                        continue;
                    }
                    $this->authorize('update', $post);
                    $old = $post->drive_link;
                    $post->update(['drive_link' => $link]);
                    $calendar->logActivity($post, $user, 'drive_link_updated', 'drive_link', $old, $link, 'Creative link updated from the month sheet.');
                    $linked++;

                    continue;
                }

                $this->authorize('create', ContentPost::class);
                if (! str_starts_with($row['date'], $month->format('Y-m'))) {
                    throw ValidationException::withMessages(["rows.{$index}.date" => 'Row ' . ($index + 1) . ' is outside ' . $month->format('F Y') . '.']);
                }
                $title = trim($row['title']);
                // Pasting the same sheet twice must not double the month.
                if ($plans->monthPosts($brand, $month)->whereDate('scheduled_at', $row['date'])->where('title', $title)->exists()) {
                    continue;
                }
                $calendar->createPost([
                    'brand_id' => $brand->id,
                    'title' => $title,
                    'post_type' => $row['post_type'] ?? 'single_image',
                    'drive_link' => $link,
                    'scheduled_at' => $row['date'] . ' 18:00',
                    'status' => 'scheduled',
                    'approval_required' => false,
                ], $user, [], $row['platforms'] ?? []);
                $added++;
            }

            return [$added, $linked];
        });

        return response()->json(['success' => true, 'message' => "Saved: {$added} new post(s), {$linked} link(s) updated."]);
    }

    public function send(Request $request, ContentMonthlyPlanService $plans)
    {
        abort_unless($this->canSend($request), 403);
        $validated = $request->validate([
            'brand_id' => 'required|integer|exists:brands,id',
            'month' => 'required|date_format:Y-m',
        ]);

        $plans->send(Brand::findOrFail($validated['brand_id']), $this->month($request), $request->user());

        return response()->json(['success' => true, 'message' => 'Month plan sent to the client.']);
    }

    /** Sending is a manager action: it needs both review and share rights. */
    private function canSend(Request $request): bool
    {
        $user = $request->user();

        return $user->can('content.review') && $user->can('share', ContentPost::class);
    }

    private function month(Request $request): Carbon
    {
        $request->validate(['month' => 'nullable|date_format:Y-m']);

        return Carbon::createFromFormat('!Y-m', $request->input('month') ?: now()->format('Y-m'));
    }
}
