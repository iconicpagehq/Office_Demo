<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLeadFollowupBulkRequest;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Services\MarketingAudienceResolver;
use App\Services\MarketingCampaignService;
use App\Services\MeetingLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Follow-ups scheduled for many leads at once, with the matching email.
 *
 * This is the bulk version of what LeadFollowupController already does for one
 * lead, and it deliberately asks the same audience resolver the leads list and
 * the segment builder ask: "the 40 rows I am looking at" and "the 40 follow-ups
 * I just created" have to be the same forty people, or the calendar and the
 * mailbox disagree about who was contacted.
 */
class LeadFollowupBulkController extends Controller
{
    public function __construct(
        private readonly MarketingAudienceResolver $resolver,
        private readonly MarketingCampaignService $campaigns,
    ) {
    }

    /**
     * Create one follow-up per targeted lead, and — when asked — mail each of
     * them from the same request.
     */
    public function store(StoreLeadFollowupBulkRequest $request): JsonResponse|RedirectResponse
    {
        $this->authorize('create', LeadFollowup::class);

        $actor = $this->actor($request);
        $audience = $request->audience();

        // The segment has to be one this person may use before its rules are
        // allowed to influence anything; the resolver would filter the leads
        // either way, but naming someone else's segment deserves its own answer.
        $this->assertSegmentUsable($audience, $actor);

        $leadIds = $this->resolver->leadIds($audience, $actor);

        if ($leadIds === []) {
            return $this->respond($request, error: 'None of those leads are yours to schedule.');
        }

        $template = $request->boolean('send_email')
            ? $this->templateFor($request)
            : null;

        if ($template !== null) {
            $this->assertMayEmail($actor);
        }

        $named = $this->namedCount($audience);

        $result = DB::transaction(function () use ($request, $leadIds, $template, $actor, $audience) {
            $followupIds = $this->schedule($request, $leadIds, $actor);

            if ($template === null) {
                return ['created' => count($followupIds), 'campaign' => null, 'sendable' => 0, 'skipped' => [], 'cooldown' => []];
            }

            $send = $this->campaigns->followupSend(
                $template,
                array_keys($followupIds),
                $followupIds,
                $actor,
                'Follow-up — '.$template->name.' — '.now()->format('d M H:i'),
                $this->campaignAudience($audience, $request),
                $request->boolean('ignore_cooldown'),
            );

            return array_merge($send, ['created' => count($followupIds)]);
        });

        // Only after the commit: a follow-up that rolled back must not have an
        // invite still travelling to a lead (D20).
        $delivered = $result['campaign'] !== null
            && $this->campaigns->drainSmall($result['campaign'], $result['sendable']);

        return $this->respond($request, array_merge($result, [
            'named' => $named,
            'matched' => count($leadIds),
            'delivered' => $delivered,
            'template' => $template?->name,
            'campaign_id' => $result['campaign']?->id,
        ]));
    }

    /**
     * Email the leads whose follow-ups are sitting past their date.
     *
     * No new follow-ups are written here: this is the "I already asked them and
     * nobody answered" sweep, so the mail is linked to the follow-up that is
     * overdue rather than to a fresh one.
     */
    public function emailOverdue(Request $request): JsonResponse|RedirectResponse
    {
        // Nothing is written to a follow-up here, so the gate is the read plus
        // the send, not an edit this request never performs.
        $this->authorize('viewAny', LeadFollowup::class);

        $data = $request->validate([
            'marketing_template_id' => ['required', 'integer', 'exists:marketing_templates,id'],
            'overdue_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'followup_type' => ['nullable', 'string', 'in:call,email,meeting,visit,other'],
            'ignore_cooldown' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $actor = $this->actor($request);
        $template = MarketingTemplate::active()->find((int) $data['marketing_template_id']);

        if ($template === null) {
            throw ValidationException::withMessages([
                'marketing_template_id' => 'That template is not active, so it cannot be sent.',
            ]);
        }

        $this->assertMayEmail($actor);

        $days = (int) ($data['overdue_days'] ?? 0);
        $deadline = now()->subDays($days);

        // Oldest overdue pending follow-up per lead, in the actor's own scope.
        // The lead side is re-scoped again by the resolver inside the send, so a
        // follow-up that points at a lead they may not mail never gets a row.
        $rows = LeadFollowup::query()
            ->with('lead')
            ->applyDataScope($actor, 'followups')
            ->where('status', 'pending')
            ->where('followup_date', '<=', $deadline)
            ->when(! empty($data['followup_type']), fn ($q) => $q->where('followup_type', $data['followup_type']))
            ->orderBy('followup_date')
            ->orderBy('id')
            ->get(['id', 'lead_id', 'followup_date', 'followup_type'])
            ->filter(fn (LeadFollowup $followup) => $followup->lead_id !== null)
            ->unique('lead_id')
            ->take((int) ($data['limit'] ?? 200));

        $followupIds = $rows->mapWithKeys(fn (LeadFollowup $followup) => [$followup->lead_id => $followup->id]);

        if ($followupIds->isEmpty()) {
            return $this->respond($request, error: 'No overdue follow-ups to email right now.');
        }

        $result = DB::transaction(fn () => $this->campaigns->followupSend(
            $template,
            $followupIds->keys()->all(),
            $followupIds->all(),
            $actor,
            'Overdue nudge — '.$template->name.' — '.now()->format('d M H:i'),
            ['followup_filter' => ['overdue' => true, 'overdue_days' => $days]],
            (bool) ($data['ignore_cooldown'] ?? false),
        ));

        $delivered = $this->campaigns->drainSmall($result['campaign'], $result['sendable']);

        return $this->respond($request, array_merge($result, [
            'named' => $followupIds->count(),
            'matched' => $followupIds->count(),
            'created' => 0,
            'delivered' => $delivered,
            'template' => $template->name,
            'campaign_id' => $result['campaign']->id,
        ]));
    }

    /**
     * How many of the proposed leads would actually receive the mail.
     *
     * The modal asks this before anything is written, because "40 selected" and
     * "email goes to 38" is the one number a salesperson needs to see *first* —
     * the two leads with no address are otherwise discovered after the fact.
     */
    public function preview(Request $request): JsonResponse
    {
        $this->authorize('create', LeadFollowup::class);

        $data = $request->validate([
            'lead_ids' => ['nullable', 'array'],
            'lead_ids.*' => ['integer'],
            'segment_id' => ['nullable', 'integer'],
            'overdue' => ['nullable', 'boolean'],
            'overdue_days' => ['nullable', 'integer', 'min:0'],
            'marketing_template_id' => ['required', 'integer', 'exists:marketing_templates,id'],
            'ignore_cooldown' => ['nullable', 'boolean'],
        ]);

        $actor = $this->actor($request);

        $audience = [];

        $ids = array_values(array_filter(array_map('intval', (array) ($data['lead_ids'] ?? []))));

        if ($ids !== []) {
            $audience['lead_ids'] = $ids;
        }

        if (! empty($data['segment_id'])) {
            $audience['segment_ids'] = [(int) $data['segment_id']];
        }

        if (! empty($data['overdue'])) {
            $audience['followup_filter'] = ['overdue' => true, 'overdue_days' => (int) ($data['overdue_days'] ?? 0)];
        }

        $this->assertSegmentUsable($audience, $actor);

        $leadIds = $this->resolver->leadIds($audience, $actor);

        if ($leadIds === []) {
            return response()->json(['error' => 'None of those leads are yours to schedule.'], 422);
        }

        $plan = $this->campaigns->inspect(
            MarketingTemplate::active()->findOrFail((int) $data['marketing_template_id']),
            $leadIds,
            $actor,
            (bool) ($data['ignore_cooldown'] ?? false),
        );

        return response()->json([
            'total' => $plan['total'],
            'sendable' => $plan['sendable'],
            'skipped' => $plan['skipped'],
            'note' => $this->note($plan['total'], $plan['sendable']),
        ]);
    }

    /**
     * One follow-up plus one timeline entry per lead.
     *
     * @param  list<int>  $leadIds
     * @return array<int, int>  lead id => new follow-up id
     */
    private function schedule(StoreLeadFollowupBulkRequest $request, array $leadIds, User $actor): array
    {
        $type = (string) $request->input('followup_type');
        $date = $request->input('followup_date');
        $isMeeting = $type === 'meeting';
        $platform = (string) ($request->input('meeting_platform') ?: 'jitsi');

        $leads = Lead::query()->whereIn('id', $leadIds)->orderBy('id')->get();

        $followupIds = [];

        foreach ($leads as $lead) {
            $followup = LeadFollowup::create([
                'lead_id' => $lead->id,
                'user_id' => $actor->id,
                'followup_date' => $date,
                'followup_type' => $type,
                // Every lead gets its own link: two people sent the same Jitsi
                // room is how a meeting becomes a group call by accident.
                'meeting_link' => $isMeeting
                    ? MeetingLinkService::generate(null, $platform, "Meeting with {$lead->name}")
                    : null,
                // The column is NOT NULL with a default, so a call or a visit
                // still needs a value rather than an explicit null.
                'meeting_platform' => $platform,
                'agenda' => $request->input('agenda'),
                'description' => $request->input('description'),
                'status' => 'pending',
            ]);

            LeadActivity::create([
                'lead_id' => $lead->id,
                'user_id' => $actor->id,
                'activity_type' => 'followup_scheduled',
                'description' => 'Follow-up scheduled: '.ucfirst($type).' on '.date('M d, Y h:i A', strtotime((string) $date)),
                'old_value' => null,
                'new_value' => $type,
            ]);

            $followupIds[$lead->id] = $followup->id;
        }

        return $followupIds;
    }

    /**
     * What the audience looked like when this was submitted, minus the explicit
     * tick — the campaign stores it so a later reader can tell a sweep from a
     * hand-picked dozen.
     *
     * @param  array<string, mixed>  $audience
     * @return array<string, mixed>
     */
    private function campaignAudience(array $audience, StoreLeadFollowupBulkRequest $request): array
    {
        unset($audience['lead_ids']);

        return $audience;
    }

    private function templateFor(StoreLeadFollowupBulkRequest $request): MarketingTemplate
    {
        $template = MarketingTemplate::active()->find((int) $request->input('marketing_template_id'));

        if ($template === null) {
            throw ValidationException::withMessages([
                'marketing_template_id' => 'That template is not active, so it cannot be sent.',
            ]);
        }

        return $template;
    }

    /**
     * @param  array<string, mixed>  $audience
     */
    private function assertSegmentUsable(array $audience, User $actor): void
    {
        $this->resolver->assertSegmentsUsable((array) ($audience['segment_ids'] ?? []), $actor);
    }

    private function assertMayEmail(User $actor): void
    {
        abort_unless(config('marketing.enabled'), 403, 'Lead email is switched off.');

        // Bulk follow-up creation is already followups.create; only the mailing
        // side is a separate grant, so a role can be given the calendar action
        // without the send.
        abort_unless(
            $actor->can('followup_email.send') || $actor->can('email_marketing.send'),
            403,
            'Your role cannot send follow-up emails.',
        );
    }

    /**
     * @param  array<string, mixed>  $audience
     */
    private function namedCount(array $audience): int
    {
        return count((array) ($audience['lead_ids'] ?? []));
    }

    private function note(int $total, int $sendable): string
    {
        if ($sendable === 0) {
            return 'None of them can be mailed — no address, or they asked us not to mail them.';
        }

        return $sendable === $total
            ? 'All '.$total.' can be mailed.'
            : 'Email goes to '.$sendable.' of '.$total.'.';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(Request $request, array $data = [], ?string $error = null): JsonResponse|RedirectResponse
    {
        $wantsJson = $request->ajax() || $request->wantsJson();

        if ($error !== null) {
            if ($wantsJson) {
                return response()->json(['error' => $error], 422);
            }

            return back()->with('error', $error);
        }

        $message = $this->successMessage($data);

        if ($wantsJson) {
            return response()->json(array_merge($data, [
                'success' => true,
                'message' => $message,
                'campaign_id' => $data['campaign_id'] ?? null,
            ]));
        }

        return back()->with('success', $message);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function successMessage(array $data): string
    {
        $created = (int) ($data['created'] ?? 0);
        $sendable = (int) ($data['sendable'] ?? 0);
        $skipped = count((array) ($data['skipped'] ?? []));
        $dropped = max(0, (int) ($data['named'] ?? 0) - (int) ($data['matched'] ?? 0));

        $parts = [];

        if ($created > 0) {
            $parts[] = 'Scheduled '.$created.' follow-up'.($created === 1 ? '' : 's');
        }

        if ($sendable > 0) {
            $verb = ($data['delivered'] ?? false) ? 'Emailed' : 'Queued email to';
            $parts[] = $verb.' '.$sendable.' lead'.($sendable === 1 ? '' : 's');
        } elseif (! empty($data['template'])) {
            $parts[] = 'No email went out — none of the matched leads could be mailed';
        }

        if ($skipped > 0 && $sendable > 0) {
            $parts[] = $skipped.' skipped (no address, duplicate, opted out, or mailed recently)';
        }

        if ($dropped > 0) {
            $parts[] = $dropped.' of the leads you picked are not yours';
        }

        return $parts === [] ? 'Nothing to do.' : implode('. ', $parts).'.';
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
