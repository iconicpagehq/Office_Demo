<?php

namespace App\Http\Controllers;

use App\Http\Requests\MarketingCampaignPreviewRequest;
use App\Http\Requests\StoreMarketingCampaignRequest;
use App\Http\Requests\UpdateMarketingCampaignRequest;
use App\Models\LeadSegment;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Rbac\DataScope;
use App\Services\MarketingAudienceResolver;
use App\Services\MarketingCampaignService;
use App\Services\MarketingTemplateRenderer;
use App\Services\MarketingTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View as ViewContract;

/**
 * Campaigns: the audience-and-template object the leads-screen button also
 * creates, but with a schedule and a cadence on top.
 *
 * Deliberately thin about mail. Everything that decides who may be mailed and
 * what they receive lives in MarketingCampaignService, so a wizard press and a
 * cron tick cannot disagree — and this controller never resolves a lead set for
 * itself except through the shared audience resolver (D18).
 *
 * Access is the shipped permission pair rather than a new one: `create` opens
 * the wizard, `edit` changes a campaign's life, `view` reads the list. That is
 * already admin + sales_manager only, so a salesperson keeps the leads screen
 * and gains nothing they can misuse (D43).
 */
class MarketingCampaignController extends Controller
{
    private const STATUS_LABELS = [
        MarketingCampaign::STATUS_DRAFT => 'Draft',
        MarketingCampaign::STATUS_SCHEDULED => 'Scheduled',
        MarketingCampaign::STATUS_SENDING => 'Sending',
        MarketingCampaign::STATUS_SENT => 'Sent',
        MarketingCampaign::STATUS_PAUSED => 'Paused',
        MarketingCampaign::STATUS_FAILED => 'Failed',
    ];

    public function __construct(
        private readonly MarketingCampaignService $campaigns,
        private readonly MarketingAudienceResolver $resolver,
        private readonly MarketingTemplateRenderer $renderer,
        private readonly MarketingTracking $tracking,
    ) {
    }

    /**
     * Campaigns and cadences. Runs sit under their definition, so a weekly
     * send is one row that says "next Monday" rather than fifty rows that each
     * claim to be the campaign.
     */
    public function index(Request $request): ViewContract|JsonResponse
    {
        $user = $request->user();

        $page = MarketingCampaign::query()
            ->visibleTo($user)
            ->where('kind', MarketingCampaign::KIND_CAMPAIGN)
            ->whereNull('parent_campaign_id')
            ->with(['template:id,name', 'creator:id,name'])
            ->withCount('runs')
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when($request->filled('q'), function ($q) use ($request): void {
                $term = trim((string) $request->input('q'));
                $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%');
            })
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        if ($this->wantsJson($request)) {
            $page->through(fn (MarketingCampaign $campaign) => $this->campaignSummary($campaign));

            return response()->json([
                'success' => true,
                'data' => $page,
                'statuses' => self::STATUS_LABELS,
            ]);
        }

        return view('marketing.campaigns.index', [
            'campaigns' => $page,
            'statuses' => self::STATUS_LABELS,
        ]);
    }

    /**
     * The sends that came from the leads screen and the follow-up sweep — the
     * same pipeline, grouped apart so the campaign list stays about campaigns.
     */
    public function quick(Request $request): ViewContract|JsonResponse
    {
        $sends = MarketingCampaign::query()
            ->visibleTo($request->user())
            ->whereIn('kind', [MarketingCampaign::KIND_ONE_CLICK, MarketingCampaign::KIND_FOLLOWUP])
            ->with(['template:id,name', 'creator:id,name'])
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        if ($this->wantsJson($request)) {
            $sends->through(fn (MarketingCampaign $send) => [
                'id' => $send->id,
                'name' => $send->name,
                'template_name' => $send->template?->name,
                'kind' => $send->kind,
                'kind_label' => $send->kind === MarketingCampaign::KIND_FOLLOWUP ? 'Follow-up mail' : 'Lead selection',
                'status' => $send->status,
                'status_label' => self::STATUS_LABELS[$send->status] ?? ucfirst((string) $send->status),
                'sent_count' => (int) $send->sent_count,
                'skipped_count' => (int) $send->skipped_count,
                'failed_count' => (int) $send->failed_count,
                'started_at' => ($send->started_at ?? $send->created_at)?->format('d M Y H:i'),
                'creator_name' => $send->creator?->name,
            ]);

            return response()->json([
                'success' => true,
                'data' => $sends,
                'statuses' => self::STATUS_LABELS,
            ]);
        }

        return view('marketing.campaigns.quick', [
            'sends' => $sends,
            'statuses' => self::STATUS_LABELS,
        ]);
    }

    public function create(Request $request): ViewContract|JsonResponse
    {
        $campaign = new MarketingCampaign(['kind' => MarketingCampaign::KIND_CAMPAIGN]);

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'campaign' => null,
                    'defaults' => [
                        'name' => '',
                        'notes' => null,
                        'audience' => ['segment_ids' => [], 'exclude_segment_ids' => [], 'filters' => []],
                        'marketing_template_id' => null,
                        'open_tracking' => false,
                        'click_tracking' => false,
                        'action' => 'draft',
                        'scheduled_at' => null,
                        'recurrence' => null,
                        'recurrence_time' => null,
                    ],
                ] + $this->wizardData(),
            ]);
        }

        return view('marketing.campaigns.create', $this->wizardData() + [
            'campaign' => $campaign,
        ]);
    }

    public function store(StoreMarketingCampaignRequest $request): RedirectResponse|JsonResponse
    {
        abort_unless(config('marketing.enabled'), 403, 'Lead email is switched off (MARKETING_ENABLED).');

        $user = $request->user();
        $template = MarketingTemplate::active()->findOrFail($request->templateId());

        $campaign = MarketingCampaign::create([
            'name' => $request->input('name'),
            'kind' => MarketingCampaign::KIND_CAMPAIGN,
            'marketing_template_id' => $template->id,
            'audience' => $request->campaignAudience(),
            'status' => MarketingCampaign::STATUS_DRAFT,
            'created_by' => $user->id,
            'notes' => $request->input('notes'),
            'open_tracking' => $request->openTracking(),
            'click_tracking' => $request->clickTracking(),
        ]);

        return $this->applyAction($request, $campaign, $user, $template);
    }

    public function edit(Request $request, MarketingCampaign $campaign): ViewContract|JsonResponse
    {
        $this->authorizeCampaign($campaign, editable: true);

        if ($this->wantsJson($request)) {
            $campaign->load(['template:id,name', 'creator:id,name']);

            return response()->json([
                'success' => true,
                'data' => [
                    'campaign' => $this->campaignSummary($campaign),
                    'defaults' => [
                        'name' => $campaign->name,
                        'notes' => $campaign->notes,
                        'audience' => (array) ($campaign->audience ?? []),
                        'marketing_template_id' => $campaign->marketing_template_id,
                        'open_tracking' => (bool) $campaign->open_tracking,
                        'click_tracking' => (bool) $campaign->click_tracking,
                        'action' => $campaign->isRecurring() ? 'repeat' : 'draft',
                        'scheduled_at' => $campaign->scheduled_at?->format('Y-m-d\TH:i'),
                        'recurrence' => $campaign->recurrence,
                        'recurrence_time' => $campaign->recurrence_time,
                    ],
                ] + $this->wizardData(),
            ]);
        }

        return view('marketing.campaigns.edit', $this->wizardData() + ['campaign' => $campaign]);
    }

    public function update(UpdateMarketingCampaignRequest $request, MarketingCampaign $campaign): RedirectResponse|JsonResponse
    {
        $this->authorizeCampaign($campaign, editable: true);

        abort_unless(config('marketing.enabled'), 403, 'Lead email is switched off (MARKETING_ENABLED).');

        $template = MarketingTemplate::active()->findOrFail($request->templateId());

        $campaign->forceFill([
            'name' => $request->input('name'),
            'marketing_template_id' => $template->id,
            'audience' => $request->campaignAudience(),
            'notes' => $request->input('notes'),
            'open_tracking' => $request->openTracking(),
            'click_tracking' => $request->clickTracking(),
            // A draft that becomes a one-off, and a cadence that becomes a
            // single send, both lose the old plan entirely.
            'recurrence' => null,
            'recurrence_time' => null,
            'recurrence_next_at' => null,
            'scheduled_at' => null,
            'template_snapshot' => null,
        ])->save();

        return $this->applyAction($request, $campaign, $request->user(), $template);
    }

    /**
     * Detail: counters from the recipient rows, the rows themselves, and — for a
     * cadence — the history each run left behind.
     */
    public function show(Request $request, MarketingCampaign $campaign): ViewContract|JsonResponse
    {
        $this->authorizeCampaign($campaign);

        $campaign->load(['template:id,name,subject', 'creator:id,name', 'parent:id,name']);

        $recipients = $campaign->recipients()
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->input('status')))
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        $skipReasons = $campaign->recipients()
            ->where('status', MarketingCampaignRecipient::STATUS_SKIPPED)
            ->whereNotNull('skip_reason')
            ->selectRaw('skip_reason, count(*) as aggregate')
            ->groupBy('skip_reason')
            ->orderByDesc('aggregate')
            ->pluck('aggregate', 'skip_reason');

        $openedCount = $campaign->recipients()->whereNotNull('opened_at')->count();
        $clickedCount = $campaign->recipients()->whereNotNull('clicked_at')->count();

        $recipientStatuses = [
            MarketingCampaignRecipient::STATUS_PENDING => 'Queued',
            MarketingCampaignRecipient::STATUS_SENDING => 'Sending',
            MarketingCampaignRecipient::STATUS_SENT => 'Sent',
            MarketingCampaignRecipient::STATUS_FAILED => 'Failed',
            MarketingCampaignRecipient::STATUS_SKIPPED => 'Skipped',
        ];

        $runs = $campaign->isRecurring()
            ? $campaign->runs()->with('template:id,name')->orderByDesc('id')->get()
            : collect();

        if ($this->wantsJson($request)) {
            $recipients->through(fn (MarketingCampaignRecipient $row) => [
                'id' => $row->id,
                'name' => $row->name,
                'email' => $row->email,
                'status' => $row->status,
                'status_label' => $recipientStatuses[$row->status] ?? $row->status,
                'skip_reason' => $row->skip_reason,
                'skip_reason_label' => $row->skip_reason ? MarketingCampaignRecipient::skipReasonWords($row->skip_reason) : null,
                'error_message' => $row->error_message,
                'sent_at' => $row->sent_at?->format('d M H:i'),
                'failed_at' => $row->failed_at?->format('d M H:i'),
                'attempts' => (int) $row->attempts,
            ]);

            return response()->json([
                'success' => true,
                'data' => [
                    'campaign' => $this->campaignSummary($campaign) + [
                        'notes' => $campaign->notes,
                        'parent' => $campaign->parent ? ['id' => $campaign->parent->id, 'name' => $campaign->parent->name] : null,
                        'audience_label' => $this->audienceLabel($campaign),
                        'started_at_label' => $campaign->started_at?->format('D d M Y H:i'),
                        'completed_at_label' => $campaign->completed_at?->format('D d M Y H:i'),
                        'scheduled_at_label' => $campaign->scheduled_at?->format('D d M Y H:i'),
                        'recurrence_next_label' => $campaign->recurrence_next_at?->format('D d M Y H:i'),
                        'opened_count' => $openedCount,
                        'clicked_count' => $clickedCount,
                        'can_send_now' => $campaign->isEditable() || $campaign->isRecurring(),
                        'can_pause' => in_array($campaign->status, [MarketingCampaign::STATUS_SENDING, MarketingCampaign::STATUS_SCHEDULED], true),
                        'can_resume' => $campaign->status === MarketingCampaign::STATUS_PAUSED,
                        'can_delete' => in_array($campaign->status, [MarketingCampaign::STATUS_DRAFT, MarketingCampaign::STATUS_SCHEDULED], true),
                        'in_flight' => in_array($campaign->status, [MarketingCampaign::STATUS_SENDING, MarketingCampaign::STATUS_SCHEDULED], true) && ! $campaign->isRecurring(),
                        'marketing_enabled' => (bool) config('marketing.enabled'),
                    ],
                    'recipients' => $recipients,
                    'skip_reasons' => $skipReasons->map(fn ($count, $reason) => [
                        'reason' => $reason,
                        'label' => MarketingCampaignRecipient::skipReasonWords($reason),
                        'count' => (int) $count,
                    ])->values(),
                    'recipient_statuses' => $recipientStatuses,
                    'runs' => $runs->map(fn (MarketingCampaign $run) => [
                        'id' => $run->id,
                        'name' => $run->name,
                        'status' => $run->status,
                        'status_label' => self::STATUS_LABELS[$run->status] ?? ucfirst((string) $run->status),
                        'started_at' => $run->started_at?->format('D d M Y H:i'),
                        'sent_count' => (int) $run->sent_count,
                        'skipped_count' => (int) $run->skipped_count,
                        'failed_count' => (int) $run->failed_count,
                    ])->values(),
                ],
            ]);
        }

        return view('marketing.campaigns.show', [
            'campaign' => $campaign,
            'recipients' => $recipients,
            'skipReasons' => $skipReasons,
            'openedCount' => $openedCount,
            'clickedCount' => $clickedCount,
            'statuses' => self::STATUS_LABELS,
            'audienceLabel' => $this->audienceLabel($campaign),
            'runs' => $runs,
            'recipientStatuses' => $recipientStatuses,
        ]);
    }

    /**
     * The bar on the detail screen. Polled, because a campaign that takes four
     * minutes to drain should not need a page reload to prove it is moving.
     */
    public function progress(MarketingCampaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($campaign);

        $campaign->refreshCounters();

        $remaining = $campaign->recipients()
            ->whereIn('status', [MarketingCampaignRecipient::STATUS_PENDING, MarketingCampaignRecipient::STATUS_SENDING])
            ->count();

        return response()->json([
            'status' => $campaign->status,
            'status_label' => self::STATUS_LABELS[$campaign->status] ?? $campaign->status,
            'percent' => $campaign->progressPercent(),
            'recipient_count' => (int) $campaign->recipient_count,
            'sent_count' => (int) $campaign->sent_count,
            'failed_count' => (int) $campaign->failed_count,
            'skipped_count' => (int) $campaign->skipped_count,
            'opened_count' => (int) $campaign->opened_count,
            'clicked_count' => (int) $campaign->clicked_count,
            'open_tracking' => (bool) $campaign->open_tracking,
            'click_tracking' => (bool) $campaign->click_tracking,
            'remaining' => $remaining,
            'next_run' => $campaign->recurrence_next_at?->toIso8601String(),
            'mailing_is_on' => (bool) config('marketing.enabled'),
        ]);
    }

    /**
     * Start a campaign now, in the browser, because the next cron tick is up to
     * sixty seconds away and someone is standing here.
     */
    public function sendNow(Request $request, MarketingCampaign $campaign): RedirectResponse|JsonResponse
    {
        // Not `editable`: a send that has already started is exactly the case
        // this button has to refuse, and it has to refuse it with a sentence
        // rather than a 403 that says nothing about the audience.
        $this->authorizeCampaign($campaign);

        abort_unless(config('marketing.enabled'), 403, 'Lead email is switched off (MARKETING_ENABLED).');

        $json = $this->wantsJson($request);
        $user = $this->actor();

        if ($campaign->isRecurring()) {
            // A cadence has no recipients of its own; running it means running
            // it once, which is a child row like any other run (D22).
            $run = $this->campaigns->startRecurringRun($campaign, $user);
            $campaign->scheduleNextRun();

            $message = sprintf('Started campaign "%s" — %d recipient(s) queued. The cadence continues on its own.', $run->name, (int) $run->recipient_count);

            if ($json) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => ['redirect' => route('marketing.campaigns.show', $run), 'campaign_id' => $run->id],
                ]);
            }

            return redirect()
                ->route('marketing.campaigns.show', $run)
                ->with('success', $message);
        }

        if (! in_array($campaign->status, [MarketingCampaign::STATUS_DRAFT, MarketingCampaign::STATUS_SCHEDULED], true)) {
            $error = match ($campaign->status) {
                MarketingCampaign::STATUS_SENDING => 'This send is still running. Pause it to stop the rest, or its own recipients are already queued.',
                MarketingCampaign::STATUS_PAUSED => 'This send is paused. Resume it — starting it again would queue the same audience a second time.',
                default => 'This campaign has already run. Sending it again would mail the same audience twice.',
            };

            if ($json) {
                return response()->json(['success' => false, 'error' => $error], 422);
            }

            return back()->with('error', $error);
        }

        $result = $this->campaigns->prepare($campaign, $user);

        $delivered = $this->campaigns->drainSmall($campaign, $result['sendable']);

        $message = $delivered
            ? sprintf('Sent to %d lead(s).', $result['sendable'])
            : sprintf('Queued %d recipient(s); they go out over the next few minutes.', $result['sendable']);

        if ($json) {
            $campaign->refresh();

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['campaign' => $this->campaignSummary($campaign)],
            ]);
        }

        return redirect()
            ->route('marketing.campaigns.show', $campaign)
            ->with('success', $message);
    }

    /**
     * Stop a send that is in front of someone, or a cadence nobody is watching.
     *
     * Rows already claimed by a tick are left alone: pulling them back would
     * mail the same lead twice, because the mail is already in transit. The
     * unclaimed rows wait, which is the whole promise of the pause button.
     */
    public function pause(Request $request, MarketingCampaign $campaign): RedirectResponse|JsonResponse
    {
        // Visibility only. `isEditable()` is false for a send in flight, and a
        // send in flight is precisely what the pause button exists for.
        $this->authorizeCampaign($campaign);

        if (! in_array($campaign->status, [MarketingCampaign::STATUS_SENDING, MarketingCampaign::STATUS_SCHEDULED], true)) {
            if ($this->wantsJson($request)) {
                return response()->json(['success' => false, 'error' => 'Only a sending or a waiting campaign can be paused.'], 422);
            }

            return back()->with('error', 'Only a sending or a waiting campaign can be paused.');
        }

        $campaign->forceFill(['status' => MarketingCampaign::STATUS_PAUSED])->save();

        $queued = $campaign->recipients()
            ->where('status', MarketingCampaignRecipient::STATUS_PENDING)
            ->count();

        $message = sprintf(
            'Paused. %d queued recipient(s) will not go out until it is resumed; anything already in the mail finishes anyway.',
            $queued
        );

        if ($this->wantsJson($request)) {
            return response()->json(['success' => true, 'warning' => true, 'message' => $message]);
        }

        return back()->with('warning', $message);
    }

    public function resume(Request $request, MarketingCampaign $campaign): RedirectResponse|JsonResponse
    {
        $this->authorizeCampaign($campaign);

        if ($campaign->status !== MarketingCampaign::STATUS_PAUSED) {
            if ($this->wantsJson($request)) {
                return response()->json(['success' => false, 'error' => 'That campaign is not paused.'], 422);
            }

            return back()->with('error', 'That campaign is not paused.');
        }

        // Where it goes depends on where it came from, and `started_at` is what
        // records that: a send that had begun goes back to the queue, a plan
        // that never fired goes back to waiting for its time.
        $campaign->forceFill([
            'status' => $campaign->started_at !== null
                ? MarketingCampaign::STATUS_SENDING
                : MarketingCampaign::STATUS_SCHEDULED,
        ])->save();

        if ($campaign->isRecurring() && $campaign->recurrence_next_at?->isPast()) {
            // Resuming last week's cadence must not fire seven sends at once.
            $campaign->scheduleNextRun();
        }

        $message = $campaign->isRecurring()
            ? 'Cadence resumed. Next run '.$campaign->recurrence_next_at?->format('D d M H:i').'. No missed runs are made up.'
            : 'Resumed. The remaining recipients go out on the next tick.';

        if ($this->wantsJson($request)) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function destroy(Request $request, MarketingCampaign $campaign): RedirectResponse|JsonResponse
    {
        $this->authorizeCampaign($campaign);

        if (! in_array($campaign->status, [MarketingCampaign::STATUS_DRAFT, MarketingCampaign::STATUS_SCHEDULED], true)) {
            if ($this->wantsJson($request)) {
                return response()->json(['success' => false, 'error' => 'A campaign that has started is the delivery log for mail that left this mailbox. It stays.'], 422);
            }

            return back()->with('error', 'A campaign that has started is the delivery log for mail that left this mailbox. It stays.');
        }

        if ($campaign->isRecurring() && $campaign->runs()->exists()) {
            if ($this->wantsJson($request)) {
                return response()->json(['success' => false, 'error' => 'That cadence has already produced runs. Pause it instead of deleting it, or the history loses what scheduled it.'], 422);
            }

            return back()->with('error', 'That cadence has already produced runs. Pause it instead of deleting it, or the history loses what scheduled it.');
        }

        $campaign->delete();

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'message' => 'Campaign deleted.',
                'data' => ['redirect' => route('marketing.campaigns.index')],
            ]);
        }

        return redirect()->route('marketing.campaigns.index')->with('success', 'Campaign deleted.');
    }

    /**
     * Step 3 of the wizard: the server's own count and one real rendered mail.
     */
    public function preview(MarketingCampaignPreviewRequest $request): JsonResponse
    {
        $template = MarketingTemplate::active()->findOrFail($request->templateId());
        $audience = $request->campaignAudience();
        $user = $request->user();

        $this->resolver->assertSegmentsUsable((array) ($audience['segment_ids'] ?? []), $user);
        $this->resolver->assertSegmentsUsable((array) ($audience['exclude_segment_ids'] ?? []), $user);

        $plan = $this->campaigns->preview(
            $template,
            $audience,
            $user,
            $request->ignoreCooldown(),
            // A campaign always names an audience rather than ticked rows, so
            // the large-audience path is the normal path here.
            true,
            $this->confirmThreshold(),
        );

        if ($plan['sample'] === null) {
            return response()->json([
                'total' => $plan['total'],
                'sendable' => 0,
                'error' => 'None of those leads are yours to mail.',
                'confirm_threshold' => $plan['threshold'],
                'confirm_required' => false,
            ], 422);
        }

        $payload = $this->renderer->payload($plan['sample'], null, $user);
        $previewRecipient = new MarketingCampaignRecipient([
            'email' => (string) $plan['sample']->email,
            'name' => (string) $plan['sample']->name,
            'merge_payload' => $payload,
        ]);
        $previewRecipient->setRelation('campaign', new MarketingCampaign([
            'open_tracking' => $request->openTracking(),
            'click_tracking' => $request->clickTracking(),
        ]));

        $rendered = $this->renderer->forRecipient(
            $previewRecipient,
            (string) $template->subject,
            (string) $template->html_body,
            route('marketing.unsubscribe.show', ['token' => Str::random(48)]),
        );

        return response()->json([
            'subject' => $rendered['subject'],
            'html' => $this->tracking->decorate($previewRecipient, $rendered['html']),
            'to' => (string) $plan['sample']->email,
            'total' => $plan['total'],
            'sendable' => $plan['sendable'],
            'skipped' => array_slice($plan['skipped'], 0, 50),
            'remaining_daily' => $plan['remaining_daily'],
            'inline_limit' => (int) config('marketing.sync_send_max', 3),
            'recurring_cap' => (int) config('marketing.recurring_max_per_run', 500),
            'confirm_threshold' => $plan['threshold'],
            'confirm_required' => $plan['confirm_required'],
        ]);
    }

    /**
     * One campaign list rule for every action: read it if it is yours to see,
     * change it if it has not become history yet.
     */
    private function authorizeCampaign(MarketingCampaign $campaign, bool $editable = false): void
    {
        abort_unless($campaign->visibleTo($this->actor()), 403, 'That campaign is not yours to see.');

        if ($editable) {
            abort_unless($campaign->isEditable(), 403, 'This campaign has already started, so its audience and copy are fixed.');
        }
    }

    /**
     * What the audience words mean for this row, in the order the resolver
     * applies them. Names are looked up from the ids the row stores, so the
     * sentence cannot describe a set the query would not produce.
     */
    private function audienceLabel(MarketingCampaign $campaign): string
    {
        $audience = (array) ($campaign->audience ?? []);

        $labelled = static function (array $ids): string {
            if ($ids === []) {
                return '';
            }

            return LeadSegment::query()->whereIn('id', $ids)->orderBy('name')->pluck('name')->implode(', ');
        };

        $include = $labelled((array) ($audience['segment_ids'] ?? []));
        $exclude = $labelled((array) ($audience['exclude_segment_ids'] ?? []));
        $filters = (array) ($audience['filters'] ?? []);

        $parts = [];

        if ($include !== '') {
            $parts[] = 'in '.$include;
        }

        if ($exclude !== '') {
            $parts[] = 'not in '.$exclude;
        }

        if ($filters !== []) {
            $parts[] = 'matching '.implode(', ', array_map(
                static fn (string $key, mixed $value): string => $key.'='.((is_scalar($value) || $value === null) ? $value : json_encode($value)),
                array_keys($filters),
                $filters
            ));
        }

        return $parts === [] ? 'every lead in this account\'s scope' : implode(' · ', $parts);
    }

    /**
     * @return array<string, mixed>
     */
    private function wizardData(): array
    {
        $user = $this->actor();

        return [
            'templates' => MarketingTemplate::query()->active()->orderBy('name')->get(['id', 'name', 'subject', 'description']),
            'segments' => LeadSegment::query()->visibleTo($user)->orderBy('name')->get(['id', 'name', 'is_shared', 'last_count']),
            'sources' => $this->resolver->query([], $user)
                ->whereNotNull('leads.source')
                ->distinct()
                ->orderBy('leads.source')
                ->pluck('leads.source')
                ->all(),
            'assignableUsers' => $this->assignableUsers($user),
            'statuses' => [
                'new' => 'New',
                'contacted' => 'Contacted',
                'follow_up' => 'Follow-Up',
                'qualified' => 'Qualified',
                'won' => 'Won',
                'converted' => 'Converted',
                'lost' => 'Lost',
            ],
            'flags' => [
                'enabled' => (bool) config('marketing.enabled'),
                'open_tracking' => (bool) config('marketing.open_tracking'),
                'click_tracking' => (bool) config('marketing.click_tracking'),
                'cooldown_hours' => (int) config('marketing.cooldown_hours', 24),
            ],
            'confirm_threshold' => $this->confirmThreshold(),
            'recurrences' => [
                MarketingCampaign::RECURRENCE_WEEKLY => 'Every week',
                MarketingCampaign::RECURRENCE_BIWEEKLY => 'Every two weeks',
                MarketingCampaign::RECURRENCE_MONTHLY => 'Every month',
            ],
            'limits' => [
                'max_per_hour' => (int) config('marketing.max_per_hour', 300),
                'sync_send_max' => (int) config('marketing.sync_send_max', 3),
                'recurring_cap' => (int) config('marketing.recurring_max_per_run', 500),
                'cooldown_hours' => (int) config('marketing.cooldown_hours', 24),
                'per_user_daily_cap' => (int) config('marketing.per_user_daily_cap', 0),
            ],
        ];
    }

    /**
     * The people a lead filter can name as its owner — the same list the leads
     * panel offers, from the same scope helper.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function assignableUsers(User $user): \Illuminate\Support\Collection
    {
        if (! ($user->isAdmin() || $user->isManager())) {
            return collect();
        }

        return User::query()
            ->whereIn('id', DataScope::teamIds($user))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function confirmThreshold(): int
    {
        return max(1, (int) config('marketing.max_per_hour', 300));
    }

    /**
     * The wizard's last step, shared by create and edit: the row exists, so
     * decide what happens to it.
     */
    private function applyAction(StoreMarketingCampaignRequest $request, MarketingCampaign $campaign, User $user, MarketingTemplate $template): RedirectResponse|JsonResponse
    {
        $json = $this->wantsJson($request);
        $audience = $request->campaignAudience();

        if ($request->action() === 'draft') {
            $message = 'Saved as a draft. Nothing has been queued yet.';

            if ($json) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => [
                        'campaign' => $this->campaignSummary($campaign->fresh(['template:id,name', 'creator:id,name'])),
                        'redirect' => route('marketing.campaigns.show', $campaign),
                    ],
                ]);
            }

            return redirect()
                ->route('marketing.campaigns.show', $campaign)
                ->with('success', $message);
        }

        if ($request->action() === 'schedule') {
            $at = $request->scheduledAt();

            $campaign->forceFill([
                'scheduled_at' => $at,
                'status' => MarketingCampaign::STATUS_SCHEDULED,
            ])->save();

            $message = $at?->isFuture()
                ? sprintf('Scheduled for %s. The audience is resolved then, not now.', $at->format('D d M Y H:i'))
                : 'Scheduled. That time has already passed, so the next tick (within a minute) starts it.';

            if ($json) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => [
                        'campaign' => $this->campaignSummary($campaign->fresh(['template:id,name', 'creator:id,name'])),
                        'redirect' => route('marketing.campaigns.show', $campaign),
                    ],
                ]);
            }

            return redirect()
                ->route('marketing.campaigns.show', $campaign)
                ->with('success', $message);
        }

        if ($request->action() === 'repeat') {
            $cadence = $request->cadence();

            $campaign->forceFill([
                'recurrence' => $cadence['recurrence'],
                'recurrence_time' => $cadence['recurrence_time'],
                'status' => MarketingCampaign::STATUS_SCHEDULED,
            ])->save();

            // Written after the cadence exists, because the first run is derived
            // from it — and both timestamps come from one call.
            $campaign->scheduleNextRun();

            $message = sprintf(
                'Cadence set: %s. First run %s. Each run is its own campaign with its own numbers.',
                $campaign->recurrenceLabel(),
                $campaign->recurrence_next_at?->format('D d M Y H:i')
            );

            if ($json) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => [
                        'campaign' => $this->campaignSummary($campaign->fresh(['template:id,name', 'creator:id,name'])),
                        'redirect' => route('marketing.campaigns.show', $campaign),
                    ],
                ]);
            }

            return redirect()
                ->route('marketing.campaigns.show', $campaign)
                ->with('success', $message);
        }

        // Send now. The count is re-resolved here rather than trusted from the
        // preview request, and an audience over the mailbox ceiling still needs
        // the typed confirm — the same guard the leads screen enforces.
        $total = $this->resolver->count($audience, $user);

        if ($total > $this->confirmThreshold() && ! $request->boolean('confirmed')) {
            $error = sprintf(
                'This audience matches %d leads — more than the %d an hour this mailbox will carry. '
                .'Nothing was sent. Confirm the number in the last step to queue it in batches.',
                $total,
                $this->confirmThreshold()
            );

            if ($json) {
                return response()->json(['success' => false, 'error' => $error], 422);
            }

            return redirect()
                ->route('marketing.campaigns.edit', $campaign)
                ->with('error', $error);
        }

        $result = $this->campaigns->prepare($campaign, $user, ['ignore_cooldown' => $request->ignoreCooldown()]);
        $delivered = $this->campaigns->drainSmall($campaign, $result['sendable']);

        if ($result['sendable'] === 0) {
            $error = sprintf(
                'Nothing to send — all %d lead(s) in that audience were filtered out as invalid, duplicate, suppressed or recently mailed.',
                $total
            );

            if ($json) {
                return response()->json(['success' => false, 'error' => $error], 422);
            }

            return redirect()
                ->route('marketing.campaigns.show', $campaign)
                ->with('error', $error);
        }

        $message = $delivered
            ? sprintf('Sent "%s" to %d of %d leads.', $template->name, $result['sendable'], $total)
            : sprintf('Queued %d of %d leads for "%s". They go out over the next few minutes.', $result['sendable'], $total, $template->name);

        if ($json) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => [
                    'campaign' => $this->campaignSummary($campaign->fresh(['template:id,name', 'creator:id,name'])),
                    'redirect' => route('marketing.campaigns.show', $campaign),
                ],
            ]);
        }

        return redirect()
            ->route('marketing.campaigns.show', $campaign)
            ->with('success', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function campaignSummary(MarketingCampaign $campaign): array
    {
        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'kind' => $campaign->kind,
            'status' => $campaign->status,
            'status_label' => self::STATUS_LABELS[$campaign->status] ?? ucfirst((string) $campaign->status),
            'is_recurring' => $campaign->isRecurring(),
            'recurrence' => $campaign->recurrence,
            'recurrence_label' => $campaign->isRecurring() ? $campaign->recurrenceLabel() : null,
            'recurrence_next_at' => $campaign->recurrence_next_at?->format('D d M H:i'),
            'scheduled_at' => $campaign->scheduled_at?->format('D d M Y H:i'),
            'progress_percent' => $campaign->progressPercent(),
            'recipient_count' => (int) $campaign->recipient_count,
            'sent_count' => (int) $campaign->sent_count,
            'skipped_count' => (int) $campaign->skipped_count,
            'failed_count' => (int) $campaign->failed_count,
            'opened_count' => (int) $campaign->opened_count,
            'clicked_count' => (int) $campaign->clicked_count,
            'template_name' => $campaign->template?->name,
            'marketing_template_id' => $campaign->marketing_template_id,
            'creator_name' => $campaign->creator?->name,
            'created_at' => $campaign->created_at?->format('d M Y'),
            'runs_count' => (int) ($campaign->runs_count ?? 0),
            'audience' => (array) ($campaign->audience ?? []),
            'open_tracking' => (bool) $campaign->open_tracking,
            'click_tracking' => (bool) $campaign->click_tracking,
            'editable' => $campaign->isEditable(),
            'notes' => $campaign->notes,
        ];
    }

    private function wantsJson(Request $request): bool
    {
        return $request->wantsJson() || $request->ajax();
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
