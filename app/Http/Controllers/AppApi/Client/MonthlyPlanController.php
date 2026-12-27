<?php

namespace App\Http\Controllers\AppApi\Client;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\ContentMonthlyPlan;
use App\Models\ContentPost;
use App\Services\ClientPortalAccessService;
use App\Services\ContentMonthlyPlanService;
use Illuminate\Http\Request;

class MonthlyPlanController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function __construct(
        private readonly ContentMonthlyPlanService $plans,
        private readonly ClientPortalAccessService $access
    ) {
    }

    public function index(Request $request)
    {
        $plans = ContentMonthlyPlan::with('brand:id,name')
            ->whereIn('client_id', $this->access->eligibleCustomerIds($request->user()))
            ->orderByDesc('month')
            ->orderBy('id')
            ->limit(60)
            ->get();

        return $this->sendResponse($plans->map(fn (ContentMonthlyPlan $plan) => $this->summary($plan))->values(), 'Plans loaded.');
    }

    public function show(Request $request, int $plan)
    {
        return $this->detail($this->find($request, $plan), 'Plan loaded.');
    }

    public function approve(Request $request, int $plan)
    {
        $record = $this->find($request, $plan);
        $validated = $request->validate(['fingerprint' => 'required|string']);
        $this->plans->approve($record, $request->user(), $validated['fingerprint']);

        return $this->detail($record, 'Month approved. Thank you.');
    }

    public function requestChanges(Request $request, int $plan)
    {
        $record = $this->find($request, $plan);
        $validated = $request->validate(['note' => 'nullable|string|max:2000']);
        $this->plans->requestChanges($record, $request->user(), $validated['note'] ?? null);

        return $this->detail($record, 'Your change requests were sent to the team.');
    }

    public function flagPost(Request $request, int $plan, int $post)
    {
        $record = $this->find($request, $plan);
        $validated = $request->validate(['comment' => 'present|nullable|string|max:2000']);
        $this->plans->flagPost($record, $post, $request->user(), $validated['comment']);

        return $this->detail($record, $validated['comment'] === null ? 'Change request withdrawn.' : 'Post marked for changes.');
    }

    public function approvePost(Request $request, int $plan, int $post)
    {
        $record = $this->find($request, $plan);
        $this->plans->approvePost($record, $post, $request->user());

        return $this->detail($record, 'Post approved.');
    }

    /** Another customer's plan is a 404, never a 403. */
    private function find(Request $request, int $plan): ContentMonthlyPlan
    {
        return ContentMonthlyPlan::with('brand:id,name')
            ->whereIn('client_id', $this->access->eligibleCustomerIds($request->user()))
            ->findOrFail($plan);
    }

    private function summary(ContentMonthlyPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'month' => $plan->month->format('Y-m'),
            'brand_name' => $plan->brand?->name,
            'status' => $plan->status,
            'client_note' => $plan->client_note,
            'post_count' => $this->plans->clientPosts($plan)->count(),
        ];
    }

    private function detail(ContentMonthlyPlan $plan, string $message)
    {
        $posts = $this->plans->clientPosts($plan)
            ->with(['brand:id,name,color', 'media', 'platformSchedules', 'approvals'])
            ->orderBy('scheduled_at')
            ->get();

        return $this->sendResponse($this->summary($plan) + [
            'fingerprint' => $this->plans->fingerprint($plan),
            'posts' => $posts->map(fn (ContentPost $post) => $this->contentPostPayload($post, '/api/v1/client/media') + [
                'change_comment' => $post->status === 'changes_requested'
                    ? $post->approvals->firstWhere('action', 'changes_requested')?->comment
                    : null,
            ])->values(),
        ], $message);
    }
}
