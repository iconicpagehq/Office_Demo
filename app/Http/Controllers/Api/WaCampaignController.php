<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\User;
use App\Models\WaCampaign;
use App\Models\WaCampaignLog;
use App\Models\WaCampaignRecipient;
use App\Models\WaTemplate;
use App\Services\WaCampaignService;
use App\Support\WaAttachment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * WhatsApp broadcasts: build the list, freeze the wording, press go, stop it.
 *
 * The state machine is the API. A campaign may be edited only while nobody has
 * been sent to, paused and resumed only by the grant that scheduled it, and
 * cancelled rows never come back — because the one thing a broadcast cannot be is
 * ambiguous about who received it. Everything a screen would want to assert is
 * read from `wa_campaign_recipients`, so the report and the database cannot drift.
 *
 * Consent is checked twice: when the list is built, and again per recipient at
 * the moment of sending. A person who replies STOP between those two points has
 * changed their mind, and the second check is the one that matters.
 */
class WaCampaignController extends Controller
{
    public function __construct(private readonly WaCampaignService $campaigns)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaCampaign::class);

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_merge(WaCampaign::STATUSES, ['all']))],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $query = WaCampaign::query()
            ->with('creator:id,name')
            ->withCount('recipients')
            ->latest('id');

        if (in_array($filters['status'] ?? 'all', WaCampaign::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }

        $page = $query->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();

        return response()->json([
            'success' => true,
            'data' => [
                'campaigns' => $page->getCollection()->map(fn (WaCampaign $c) => $this->present($c)),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ],
                'statuses' => WaCampaign::STATUSES,
            ],
        ]);
    }

    public function show(Request $request, WaCampaign $campaign): JsonResponse
    {
        $this->authorize('view', $campaign);

        $validated = $request->validate([
            'recipient_status' => ['nullable', Rule::in([
                WaCampaignRecipient::STATUS_PENDING, WaCampaignRecipient::STATUS_SENDING,
                WaCampaignRecipient::STATUS_SENT, WaCampaignRecipient::STATUS_FAILED,
                WaCampaignRecipient::STATUS_SKIPPED, WaCampaignRecipient::STATUS_CANCELLED, 'all',
            ])],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $this->campaigns->reconcile($campaign);

        $statuses = [
            WaCampaignRecipient::STATUS_PENDING, WaCampaignRecipient::STATUS_SENDING,
            WaCampaignRecipient::STATUS_SENT, WaCampaignRecipient::STATUS_FAILED,
            WaCampaignRecipient::STATUS_SKIPPED, WaCampaignRecipient::STATUS_CANCELLED,
        ];

        $recipients = WaCampaignRecipient::query()
            ->where('wa_campaign_id', $campaign->id)
            ->when(
                in_array($validated['recipient_status'] ?? 'all', $statuses, true),
                fn ($q) => $q->where('status', $validated['recipient_status']),
            )
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 25))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => array_merge($this->present($campaign->load('creator:id,name')), [
                'recipients' => $recipients->getCollection()->map(fn (WaCampaignRecipient $r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'phone' => $r->phone,
                    'lead_id' => $r->lead_id,
                    'status' => $r->status,
                    'skip_reason' => $r->skip_reason,
                    'skip_label' => WaCampaignRecipient::SKIP_REASONS[$r->skip_reason] ?? null,
                    'error' => $r->error,
                    'attempts' => (int) $r->attempts,
                    'message_id' => $r->wa_message_id,
                    'queued_at' => optional($r->queued_at)->toIso8601String(),
                    'sent_at' => optional($r->sent_at)->toIso8601String(),
                ]),
                'meta' => [
                    'current_page' => $recipients->currentPage(),
                    'last_page' => $recipients->lastPage(),
                    'total' => $recipients->total(),
                ],
                'logs' => $campaign->logs()->limit(50)->get()->map(fn (WaCampaignLog $l) => [
                    'action' => $l->action,
                    'detail' => $l->detail,
                    'user' => $l->user?->name,
                    'at' => optional($l->created_at)->toIso8601String(),
                ]),
            ]),
        ]);
    }

    /**
     * Create, and — when the caller asked for a schedule — build the list now.
     *
     * Building at creation rather than at first send is the decision that makes
     * the consent checks reviewable: the person approving the campaign sees the
     * exact rows that will be messaged, and can delete the draft before any of
     * them exist on the wire.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', WaCampaign::class);

        $validated = $this->validateCampaign($request);
        $user = $request->user();

        $campaign = new WaCampaign();
        $campaign->forceFill($this->fillableFrom($validated, $user));
        $campaign->status = WaCampaign::STATUS_DRAFT;
        $campaign->created_by = $user->id;
        $campaign->save();

        $template = $this->templateFor($validated);

        if ($template === null) {
            $campaign->delete();

            return response()->json(['success' => false, 'message' => 'Pick a saved message to send.'], 422);
        }

        $this->freeze($campaign, $template, $validated);
        $this->attach($request, $campaign);

        if (! empty($validated['scheduled_at'])) {
            $built = $this->campaigns->buildRecipients($campaign, $user);

            $campaign->forceFill([
                'status' => WaCampaign::STATUS_SCHEDULED,
                'scheduled_at' => $validated['scheduled_at'],
            ])->save();

            WaCampaignLog::record($campaign, 'scheduled', 'Scheduled for '.Str::limit((string) $validated['scheduled_at'], 40).'.', $user->id);

            $campaign->refresh();

            return response()->json([
                'success' => true,
                'message' => "Campaign scheduled. {$built['added']} to send, {$built['skipped']} skipped.",
                'data' => $this->present($campaign),
            ], 201);
        }

        WaCampaignLog::record($campaign, 'created', 'Saved as a draft.', $user->id);

        return response()->json(['success' => true, 'data' => $this->present($campaign)], 201);
    }

    public function update(Request $request, WaCampaign $campaign): JsonResponse
    {
        $this->authorize('update', $campaign);

        if (! $campaign->isEditable()) {
            return response()->json([
                'success' => false,
                'message' => 'This campaign has already sent. Pause or cancel it instead of editing — the wording people received is a fact.',
            ], 409);
        }

        $validated = $this->validateCampaign($request);
        $template = $this->templateFor($validated);

        if ($template === null) {
            return response()->json(['success' => false, 'message' => 'Pick a saved message to send.'], 422);
        }

        $campaign->forceFill($this->fillableFrom($validated, $request->user()))->save();
        $this->freeze($campaign, $template, $validated);
        $this->attach($request, $campaign);
        WaCampaignLog::record($campaign, 'edited', 'Wording and audience updated.', $request->user()->id);

        return response()->json(['success' => true, 'data' => $this->present($campaign->fresh())]);
    }

    /**
     * The audience breakdown, live, before anything is written.
     */
    public function preview(Request $request): JsonResponse
    {
        $this->authorize('create', WaCampaign::class);

        $validated = $request->validate([
            'audience' => ['required', 'array'],
            'audience.lead_ids' => ['nullable', 'array'],
            'audience.lead_ids.*' => ['integer'],
            'audience.segment_ids' => ['nullable', 'array'],
            'audience.segment_ids.*' => ['integer'],
            'audience.filters' => ['nullable', 'array'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->campaigns->preview((array) $validated['audience'], $request->user()),
        ]);
    }

    /**
     * Build the list and let the tick start it.
     *
     * "Start now" and "schedule" end in the same place — a scheduled row the
     * per-minute tick picks up — so there is one send path, not a fast one for
     * the button and a slow one for the clock.
     */
    public function start(Request $request, WaCampaign $campaign): JsonResponse
    {
        $this->authorize('start', $campaign);

        if (in_array($campaign->status, [WaCampaign::STATUS_COMPLETED, WaCampaign::STATUS_CANCELLED], true)) {
            return response()->json(['success' => false, 'message' => 'That campaign is finished. Duplicate it instead.'], 409);
        }

        $pending = $campaign->recipients()->pending()->count();

        if ($pending === 0) {
            $this->campaigns->buildRecipients($campaign, $request->user());
        }

        $campaign->refresh();

        if ($campaign->recipients()->pending()->count() === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Nobody in that audience can be messaged — everyone is opted out, suppressed, or has no usable number.',
            ], 422);
        }

        // Checked against a real recipient rather than against the template: a
        // campaign that starts and then fails 600 rows for "{{company}}" has spent
        // the day's goodwill on a sentence that could never be completed.
        if (($unfilled = $this->unfilledFields($campaign)) !== []) {
            return response()->json([
                'success' => false,
                'message' => 'These fields are empty for the people on this list: '.implode(', ', $unfilled).'. Fill them, or pick different wording.',
            ], 422);
        }

        $campaign->forceFill([
            'status' => WaCampaign::STATUS_RUNNING,
            'scheduled_at' => $campaign->scheduled_at ?: now(),
        ])->save();

        WaCampaignLog::record($campaign, 'started', " {$campaign->recipients()->pending()->count()} recipient(s) queued for the next tick.", $request->user()->id);

        return response()->json(['success' => true, 'message' => 'Campaign is running.', 'data' => $this->present($campaign)]);
    }

    public function pause(Request $request, WaCampaign $campaign): JsonResponse
    {
        $this->authorize('pause', $campaign);

        if ($campaign->status !== WaCampaign::STATUS_RUNNING) {
            return response()->json(['success' => false, 'message' => 'Only a running campaign can be paused.'], 409);
        }

        $campaign->forceFill([
            'status' => WaCampaign::STATUS_PAUSED,
            'paused_by' => $request->user()->id,
            'paused_at' => now(),
        ])->save();

        $campaign->refreshCounters();
        WaCampaignLog::record($campaign, 'paused', Str::limit(trim((string) $request->input('reason')) ?: 'Paused from the CRM.', 300), $request->user()->id);

        return response()->json(['success' => true, 'message' => 'Paused. Messages already queued will still go out.', 'data' => $this->present($campaign)]);
    }

    public function resume(Request $request, WaCampaign $campaign): JsonResponse
    {
        $this->authorize('pause', $campaign);

        if ($campaign->status !== WaCampaign::STATUS_PAUSED) {
            return response()->json(['success' => false, 'message' => 'That campaign is not paused.'], 409);
        }

        $campaign->forceFill(['status' => WaCampaign::STATUS_RUNNING, 'paused_by' => null, 'paused_at' => null])->save();
        WaCampaignLog::record($campaign, 'resumed', 'Resumed from the CRM.', $request->user()->id);

        return response()->json(['success' => true, 'message' => 'Resumed.', 'data' => $this->present($campaign)]);
    }

    /**
     * Stop, and mark the ones that never went out.
     *
     * Cancelling writes `cancelled` on the pending rows rather than deleting them,
     * so the report still adds up to the audience that was approved — and so a
     * resume button cannot be invented later by someone who wants the numbers to
     * look better.
     */
    public function cancel(Request $request, WaCampaign $campaign): JsonResponse
    {
        $this->authorize('cancel', $campaign);

        if (in_array($campaign->status, [WaCampaign::STATUS_COMPLETED, WaCampaign::STATUS_CANCELLED], true)) {
            return response()->json(['success' => false, 'message' => 'That campaign is already closed.'], 409);
        }

        $cancelled = WaCampaignRecipient::query()
            ->where('wa_campaign_id', $campaign->id)
            ->where('status', WaCampaignRecipient::STATUS_PENDING)
            ->update(['status' => WaCampaignRecipient::STATUS_CANCELLED, 'skip_reason' => null]);

        $campaign->forceFill(['status' => WaCampaign::STATUS_CANCELLED, 'completed_at' => now()])->save();
        $campaign->refreshCounters();

        WaCampaignLog::record(
            $campaign,
            'cancelled',
            $cancelled.' recipient(s) never sent. '.Str::limit(trim((string) $request->input('reason')) ?: 'Cancelled from the CRM.', 240),
            $request->user()->id,
        );

        return response()->json(['success' => true, 'message' => 'Campaign cancelled.', 'data' => $this->present($campaign->fresh())]);
    }

    public function destroy(Request $request, WaCampaign $campaign): JsonResponse
    {
        $this->authorize('delete', $campaign);

        if ($campaign->sent_count > 0 || $campaign->recipients()->whereIn('status', [
            WaCampaignRecipient::STATUS_SENDING, WaCampaignRecipient::STATUS_SENT,
        ])->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This campaign sent messages. Cancel it and keep the record — the messages are still on people\'s phones.',
            ], 409);
        }

        $campaign->delete();

        return response()->json(['success' => true, 'message' => 'Draft deleted.']);
    }

    /**
     * One file for the whole campaign, on the private disk.
     *
     * Stored by the campaign rather than by each message so a thousand recipients
     * read one copy off the disk, and so the file is still there for the report
     * after the messages are pruned.
     */
    private function attach(Request $request, WaCampaign $campaign): void
    {
        $file = $request->file('attachment');

        if (! $file instanceof UploadedFile) {
            return;
        }

        $attachment = WaAttachment::store($file, 'wa/campaign/'.$campaign->id);

        $campaign->forceFill([
            'media_path' => $attachment['path'],
            'media_name' => $attachment['name'],
            'media_mime' => $attachment['mime'],
            'media_size' => $attachment['size'],
        ])->save();
    }

    private function templateFor(array $validated): ?WaTemplate
    {
        $id = $validated['wa_template_id'] ?? null;

        if ($id === null) {
            return null;
        }

        return WaTemplate::query()->where('is_active', true)->find((int) $id);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function fillableFrom(array $validated, User $user): array
    {
        return [
            'name' => Str::limit(trim($validated['name']), 140, ''),
            'description' => Str::limit(trim((string) ($validated['description'] ?? '')), 2000, '') ?: null,
            'wa_template_id' => $validated['wa_template_id'] ?? null,
            'audience' => (array) ($validated['audience'] ?? []),
            'interval_ms' => max(1000, (int) ($validated['interval_ms'] ?? config('whatsapp.campaign_interval_ms', 4000))),
            'max_per_day' => min(
                (int) config('whatsapp.campaign_daily_cap', 100),
                max(1, (int) ($validated['max_per_day'] ?? config('whatsapp.campaign_daily_cap', 100))),
            ),
            'notes' => Str::limit(trim((string) ($validated['notes'] ?? '')), 2000, '') ?: null,
        ];
    }

    /**
     * Freeze the wording as it stands right now.
     *
     * Snapshotted rather than rendered live, for the same reason the email engine
     * does it: a quick reply edited next week must not quietly change what a
     * campaign that already went out says it sent.
     */
    private function freeze(WaCampaign $campaign, WaTemplate $template, array $validated): void
    {
        $campaign->forceFill([
            'body_snapshot' => $template->body,
            'variables_snapshot' => (array) ($validated['variables'] ?? []),
        ])->save();
    }

    /**
     * Placeholders the first real recipient cannot answer.
     *
     * One probe, not the whole list: the question a manager is being asked is "is
     * this copy fillable at all", and the dispatch loop refuses each row
     * individually later, so a lead with no company never receives another
     * lead's company.
     *
     * @return list<string>
     */
    private function unfilledFields(WaCampaign $campaign): array
    {
        $body = (string) $campaign->body_snapshot;
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $body, $matches);

        $wanted = array_values(array_unique($matches[1] ?? []));

        if ($wanted === []) {
            return [];
        }

        $leadId = $campaign->recipients()->whereNotNull('lead_id')->orderBy('id')->value('lead_id');
        $lead = $leadId === null ? null : Lead::query()->find($leadId);
        $context = array_merge((array) $campaign->variables_snapshot, WaTemplate::contextFor($lead));

        return array_values(array_diff($wanted, array_keys($context)));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(WaCampaign $campaign): array
    {
        $total = max(1, (int) $campaign->recipient_count);
        $sent = (int) $campaign->sent_count;

        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'description' => $campaign->description,
            'status' => $campaign->status,
            'body' => $campaign->body_snapshot,
            'template_id' => $campaign->wa_template_id,
            'audience' => (array) $campaign->audience,
            'scheduled_at' => optional($campaign->scheduled_at)->toIso8601String(),
            'started_at' => optional($campaign->started_at)->toIso8601String(),
            'completed_at' => optional($campaign->completed_at)->toIso8601String(),
            'paused_at' => optional($campaign->paused_at)->toIso8601String(),
            'paused_by' => $campaign->pauser?->name,
            'interval_ms' => (int) $campaign->interval_ms,
            'max_per_day' => (int) $campaign->max_per_day,
            'budget_left_today' => max(0, $this->campaigns->budgetLeft($campaign)),
            'counts' => [
                'recipients' => (int) $campaign->recipient_count,
                'sent' => $sent,
                'failed' => (int) $campaign->failed_count,
                'skipped' => (int) $campaign->skipped_count,
                'pending' => $campaign->recipients()->pending()->count(),
                'sending' => $campaign->recipients()->where('status', WaCampaignRecipient::STATUS_SENDING)->count(),
            ],
            'progress' => (int) round((($sent + (int) $campaign->failed_count + (int) $campaign->skipped_count) / $total) * 100),
            'editable' => $campaign->isEditable(),
            'attachment' => $campaign->hasAttachment() ? ['name' => $campaign->media_name] : null,
            'created_by' => $campaign->creator?->name ?? (isset($campaign->created_by) ? User::query()->find($campaign->created_by)?->name : null),
            'created_at' => optional($campaign->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCampaign(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:140'],
            'description' => ['nullable', 'string', 'max:2000'],
            'wa_template_id' => ['required', 'integer', 'exists:wa_templates,id'],
            'variables' => ['nullable', 'array'],
            'audience' => ['required', 'array'],
            'audience.lead_ids' => ['nullable', 'array'],
            'audience.lead_ids.*' => ['integer'],
            'audience.segment_ids' => ['nullable', 'array'],
            'audience.segment_ids.*' => ['integer'],
            'audience.exclude_segment_ids' => ['nullable', 'array'],
            'audience.exclude_segment_ids.*' => ['integer'],
            'audience.filters' => ['nullable', 'array'],
            'interval_ms' => ['nullable', 'integer', 'min:1000', 'max:600000'],
            'max_per_day' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'scheduled_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'max:'.WaAttachment::maxKb()],
        ]);
    }
}
