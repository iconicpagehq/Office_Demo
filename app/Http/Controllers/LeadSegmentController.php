<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLeadSegmentRequest;
use App\Http\Requests\UpdateLeadSegmentRequest;
use App\Models\LeadSegment;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Rbac\DataScope;
use App\Services\GeminiAssistantService;
use App\Services\MarketingAudienceResolver;
use App\Services\MarketingSegmentRuleValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;

/**
 * Saved lead filters.
 *
 * A segment stores rules, never lead ids, so every consumer — this list, the
 * leads screen, a campaign, a recurring send — asks the resolver the same
 * question at the moment it needs the answer (D16).
 */
class LeadSegmentController extends Controller
{
    public function __construct(
        private readonly MarketingAudienceResolver $resolver,
        private readonly MarketingSegmentRuleValidator $validator,
        private readonly GeminiAssistantService $assistant,
    ) {
    }

    public function index(Request $request): View|JsonResponse
    {
        $user = $request->user();

        $segments = LeadSegment::query()
            ->visibleTo($user)
            ->with('creator')
            ->orderByDesc('id')
            ->get();

        $counts = $segments->mapWithKeys(fn (LeadSegment $segment) => [
            $segment->id => $this->resolver->countSegment($segment, $user),
        ]);

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'segments' => $segments->map(fn (LeadSegment $segment) => $this->segmentPayload($segment, $user))->values(),
                    'counts' => $counts,
                ] + $this->fieldOptions($user),
            ]);
        }

        return view('leads.segments.index', [
            'segments' => $segments,
            'counts' => $counts,
        ] + $this->fieldOptions($user));
    }

    public function create(Request $request): View|JsonResponse
    {
        $prefill = $this->prefillFromListFilter($request);

        $segment = new LeadSegment(['rules' => $prefill['rules'], 'is_shared' => false]);

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'segment' => $this->segmentPayload($segment, $request->user()),
                    'unmappable' => $prefill['unmappable'],
                ] + $this->fieldOptions($request->user()),
            ]);
        }

        return view('leads.segments.create', [
            'segment' => $segment,
            'unmappable' => $prefill['unmappable'],
        ] + $this->fieldOptions($request->user()));
    }

    /**
     * Turn the leads-list panel's own query string into starter rules.
     *
     * "Save this filter as a segment" must not silently drop part of what the
     * person is looking at, so anything the rule grammar cannot express — the
     * free-text search box — comes back as a named gap for the screen to say out
     * loud instead of vanishing.
     *
     * @return array{rules: array<string, mixed>, unmappable: list<string>}
     */
    private function prefillFromListFilter(Request $request): array
    {
        $rules = [];
        $unmappable = [];

        foreach (['status', 'source', 'assigned_to'] as $field) {
            $value = $request->query($field);

            if ($value === null || $value === '') {
                continue;
            }

            // The list filters are single values; the builder's controls are
            // lists, and the validator expects the shape the UI would send.
            $rules[] = [
                'field' => $field,
                'operator' => 'in',
                'value' => $field === 'assigned_to' ? [(int) $value] : [(string) $value],
            ];
        }

        if (trim((string) $request->query('search')) !== '') {
            $unmappable[] = 'the search text';
        }

        return [
            'rules' => $rules === [] ? [] : ['groups' => [$rules]],
            'unmappable' => $unmappable,
        ];
    }

    public function store(StoreLeadSegmentRequest $request): RedirectResponse|JsonResponse
    {
        $segment = LeadSegment::create([
            ...$request->safe()->only(['name', 'description']),
            'rules' => $request->segmentRules(),
            'is_shared' => $request->boolean('is_shared'),
            'created_by' => $request->user()->id,
        ]);

        $message = $segment->name.' now matches '.$this->resolver->countSegment($segment, $request->user()).' of your leads.';

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['segment' => $this->segmentPayload($segment, $request->user())],
            ]);
        }

        return redirect()->route('lead_segments.index')->with('success', $message);
    }

    public function edit(Request $request, LeadSegment $segment): View|JsonResponse
    {
        $this->authorizeVisible($segment, $request->user());

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'segment' => $this->segmentPayload($segment, $request->user()),
                ] + $this->fieldOptions($request->user()),
            ]);
        }

        return view('leads.segments.edit', [
            'segment' => $segment,
        ] + $this->fieldOptions($request->user()));
    }

    public function update(UpdateLeadSegmentRequest $request, LeadSegment $segment): RedirectResponse|JsonResponse
    {
        $segment->update([
            ...$request->safe()->only(['name', 'description']),
            'rules' => $request->segmentRules(),
            'is_shared' => $request->boolean('is_shared'),
        ]);

        $message = $segment->name.' now matches '.$this->resolver->countSegment($segment, $request->user()).' of your leads.';

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['segment' => $this->segmentPayload($segment, $request->user())],
            ]);
        }

        return redirect()->route('lead_segments.index')->with('success', $message);
    }

    /**
     * Publish or un-publish. Un-publishing only hides the segment; a campaign
     * that already used it keeps its frozen recipients.
     */
    public function share(Request $request, LeadSegment $segment): RedirectResponse|JsonResponse
    {
        $this->authorizeEditable($segment, $request->user());

        $segment->update(['is_shared' => ! $segment->is_shared]);

        $message = $segment->is_shared
            ? $segment->name.' is now shared with the sales team.'
            : $segment->name.' is private again.';

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['segment' => $this->segmentPayload($segment, $request->user())],
            ]);
        }

        return back()->with('success', $message);
    }

    public function destroy(Request $request, LeadSegment $segment): RedirectResponse|JsonResponse
    {
        $this->authorizeEditable($segment, $request->user());

        $segment->delete();

        $message = $segment->name.' was deleted. Sends already queued are unchanged.';

        if ($this->wantsJson($request)) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * The live count beside the builder, for a rule set that has not been saved
     * yet — and for a saved one, so the list can refresh a number without
     * reloading the page.
     */
    public function preview(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($request->filled('segment_id')) {
            $rules = (array) $this->findVisible((int) $request->input('segment_id'), $user)->rules;
        } else {
            $rules = (array) $request->input('rules');
        }

        try {
            $count = $this->resolver->countDraft($rules, $user);
            $mailable = $this->resolver->mailableDraftCount($rules, $user);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['rules' => $e->getMessage()]);
        }

        return response()->json([
            'count' => $count,
            'mailable' => $mailable,
            'note' => $this->mailableNote($count, $mailable),
        ]);
    }

    /**
     * Draft segment rules from a plain-English request.
     *
     * Two gates, in this order: the writer may only name fields the builder
     * offers, and what it returns must pass the same validator a hand-built
     * segment passes. Nothing is stored — the builder fills its controls and
     * the person still presses Save segment.
     */
    public function assist(Request $request): JsonResponse
    {
        $data = $request->validate([
            'prompt' => 'required|string|min:3|max:1000',
        ]);

        try {
            $draft = $this->assistant->segmentRules($data['prompt'], $this->validator->catalogue());
        } catch (RuntimeException $e) {
            Log::warning('Segment AI assist failed', [
                'user_id' => $request->user()->id,
                'reason' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 503);
        }

        try {
            $clean = $this->validator->validate(['groups' => $draft['groups']]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $draft['clarification'] ?? $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'groups' => $clean['groups'],
            'clarification' => $draft['clarification'],
        ]);
    }

    private function wantsJson(Request $request): bool
    {
        return $request->wantsJson() || $request->ajax();
    }

    /**
     * @return array<string, mixed>
     */
    private function segmentPayload(LeadSegment $segment, User $user): array
    {
        return [
            'id' => $segment->id,
            'name' => $segment->name,
            'description' => $segment->description,
            'rules' => $segment->rules ?? ['groups' => []],
            'is_shared' => (bool) $segment->is_shared,
            'owned' => $segment->isOwnedBy($user->id),
            'editable' => $segment->editableBy($user),
            'creator' => $segment->creator ? [
                'id' => $segment->creator->id,
                'name' => $segment->creator->name,
            ] : null,
            'created_at' => $segment->created_at?->toIso8601String(),
            'created_ago' => $segment->created_at?->diffForHumans(),
        ];
    }

    /**
     * Field catalogue + the option lists its controls read from, gathered once
     * so create, edit and index cannot describe the same field three ways.
     *
     * @return array<string, mixed>
     */
    private function fieldOptions(User $user): array
    {
        if ($user->isAdmin()) {
            $users = User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        } elseif ($user->isManager()) {
            $users = User::query()->whereIn('id', DataScope::teamIds($user))
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']);
        } else {
            // A salesperson only ever filters their own leads, so the one option
            // they are offered is the only one that could match.
            $users = collect([$user]);
        }

        return [
            'fields' => $this->validator->catalogue(),
            'operators' => $this->operatorLabels(),
            'options' => [
                'user' => $users->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
                'source' => $this->resolver->query([], $user)
                    ->whereNotNull('leads.source')
                    ->distinct()
                    ->orderBy('leads.source')
                    ->pluck('leads.source')
                    ->all(),
                'template' => MarketingTemplate::query()->active()->orderBy('name')->get(['id', 'name'])
                    ->map(fn (MarketingTemplate $t) => ['id' => $t->id, 'name' => $t->name])
                    ->all(),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function operatorLabels(): array
    {
        return $this->validator->operatorLabels();
    }

    private function findVisible(int $segmentId, User $user): LeadSegment
    {
        return LeadSegment::query()->visibleTo($user)->findOrFail($segmentId);
    }

    private function authorizeVisible(LeadSegment $segment, User $user): void
    {
        abort_unless($segment->isOwnedBy($user->id) || $segment->is_shared, 403, 'That segment is not yours to use.');
    }

    private function authorizeEditable(LeadSegment $segment, User $user): void
    {
        $this->authorizeVisible($segment, $user);

        abort_unless($segment->editableBy($user), 403, 'Only its owner or a team publisher can change that segment.');
    }

    /**
     * The matched number is what the leads list will show; the mailable number
     * is what a click would actually send. Both are said, because a 40-lead
     * segment does not mean 40 emails once six of them opted out.
     */
    private function mailableNote(int $matched, int $mailable): string
    {
        if ($matched === 0) {
            return 'No lead of yours matches these rules yet.';
        }

        if ($mailable === 0) {
            return 'None of them have an address that can be mailed.';
        }

        $excluded = $matched - $mailable;

        if ($excluded === 0) {
            return 'All of them can be mailed.';
        }

        return $mailable.' can be mailed — the other '.$excluded.' have no address or are on the do-not-mail list.';
    }
}
