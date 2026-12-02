<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns "an audience and a template" into recipient rows, and nothing else.
 *
 * No SMTP happens in here. prepare() is the single place that decides who may
 * be mailed, so a quick send, a campaign and a recurring run cannot disagree
 * about what a suppressed address or a cooldown window means.
 */
class MarketingCampaignService
{
    public function __construct(
        private readonly MarketingAudienceResolver $resolver,
        private readonly MarketingTemplateRenderer $renderer,
    ) {
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{sendable: int, skipped: list<array{lead_id: int|null, email: string, reason: string, name: string}>, cooldown: list<int>, remaining_daily: int}
     */
    public function prepare(MarketingCampaign $campaign, User $actor, array $options = []): array
    {
        $campaign->loadMissing('template');

        if (empty($campaign->template_snapshot) && $campaign->template !== null) {
            $campaign->forceFill(['template_snapshot' => $campaign->template->snapshot()])->save();
        }

        $templateId = $campaign->marketing_template_id;
        $ignoreCooldown = (bool) ($options['ignore_cooldown'] ?? false);

        $audience = $campaign->audience ?? [];

        // Decided here rather than in the controller because this is the one
        // place every send passes through — including the recurring run that
        // fires at 10:00 on a Monday with nobody looking at a screen. A shared
        // filter that has since gone private must stop the send, not widen it.
        $this->resolver->assertSegmentsUsable((array) ($audience['segment_ids'] ?? []), $actor);
        $this->resolver->assertSegmentsUsable((array) ($audience['exclude_segment_ids'] ?? []), $actor);

        $query = $this->resolver->query($audience, $actor)
            ->with(['assignedUser', 'creator'])
            ->orderBy('leads.id');

        // A cadence can name half the lead table, so an unattended run carries
        // its own ceiling rather than inheriting the mailbox one. Bounded in SQL
        // because the point is not to load the overflow into memory at all.
        if (($limit = (int) ($options['recipient_limit'] ?? 0)) > 0) {
            $query->limit($limit);
        }

        $leads = $query->get();

        $plan = $this->evaluate($leads, $templateId, $actor, $ignoreCooldown, $this->followupsFor($options['followup_ids'] ?? []));

        if ($plan['sendable'] > 0) {
            $this->insertRecipients($campaign, $plan['rows'], $templateId);
        }

        $campaign->forceFill([
            'recipient_count' => $plan['sendable'],
            'pre_queue_skipped_count' => count($plan['skipped']),
            'skipped_count' => count($plan['skipped']),
            'status' => MarketingCampaign::STATUS_SENDING,
            'started_at' => $campaign->started_at ?? now(),
        ])->save();

        return [
            'sendable' => $plan['sendable'],
            'skipped' => $plan['skipped'],
            'cooldown' => $plan['cooldown'],
            'remaining_daily' => $plan['remaining_daily'],
        ];
    }

    /**
     * The one-click path: create the campaign row, freeze the recipients, and
     * send inline when the selection is small enough for SMTP to fit inside the
     * request. Larger selections return immediately and cron drains them.
     *
     * @param  list<int>  $leadIds
     * @param  array<string, mixed>  $filters
     * @return array{campaign: MarketingCampaign, sendable: int, delivered: bool, skipped: list<array<string, mixed>>, cooldown: list<int>, remaining_daily: int}
     */
    public function quickSend(
        MarketingTemplate $template,
        array $leadIds,
        User $actor,
        bool $ignoreCooldown = false,
        array $extraAudience = [],
    ): array {
        $audience = array_merge(
            ['lead_ids' => array_values(array_unique(array_filter(array_map('intval', $leadIds))))],
            $extraAudience,
        );

        $campaign = MarketingCampaign::create([
            'name' => 'Quick — '.$template->name.' — '.now()->format('d M H:i'),
            'kind' => MarketingCampaign::KIND_ONE_CLICK,
            'marketing_template_id' => $template->id,
            'template_snapshot' => $template->snapshot(),
            'audience' => $audience,
            'status' => MarketingCampaign::STATUS_DRAFT,
            'created_by' => $actor->id,
        ]);

        $result = $this->prepare($campaign, $actor, ['ignore_cooldown' => $ignoreCooldown]);

        $delivered = $this->drainSmall($campaign, $result['sendable']);

        return array_merge($result, [
            'campaign' => $campaign,
            'delivered' => $delivered,
        ]);
    }

    /**
     * Read-only version of the same decisions, used by the modal to show an
     * honest "will send to 2 of 3" before anything is written.
     *
     * @param  list<int>  $leadIds
     * @return array{total: int, sendable: int, skipped: list<array<string, mixed>>, cooldown: list<int>, remaining_daily: int}
     */
    public function inspect(MarketingTemplate $template, array $leadIds, User $actor, bool $ignoreCooldown = false): array
    {
        return $this->inspectAudience($template, ['lead_ids' => $leadIds], $actor, $ignoreCooldown);
    }

    /**
     * The same read for any audience shape the resolver understands — ticked
     * rows, the live filter, or a saved segment.
     *
     * One method holds the decision logic for all three, which is what lets the
     * modal promise that the number it showed is the number the send will use
     * even when the target is 400 leads nobody ticked.
     *
     * @param  array<string, mixed>  $audience
     * @return array{total: int, sendable: int, skipped: list<array<string, mixed>>, cooldown: list<int>, remaining_daily: int, sample: Lead|null}
     */
    public function inspectAudience(MarketingTemplate $template, array $audience, User $actor, bool $ignoreCooldown = false): array
    {
        $leads = $this->resolver->query($audience, $actor)
            ->with(['assignedUser', 'creator'])
            ->orderBy('leads.id')
            ->get();

        $plan = $this->evaluate($leads, $template->id, $actor, $ignoreCooldown);

        return [
            'total' => $leads->count(),
            'sendable' => $plan['sendable_count'],
            'skipped' => $plan['skipped'],
            'cooldown' => $plan['cooldown'],
            'remaining_daily' => $plan['remaining_daily'],
            // Handed back so the preview can render one real lead without a
            // second pass over the same audience.
            'sample' => $leads->first(),
        ];
    }

    /**
     * The number and the copy a sender confirms against.
     *
     * One implementation for the leads-screen modal and the campaign wizard: if
     * the two ever differed, the figure a person agreed to would not be the
     * figure mailed, which is the one promise this tool has to keep.
     *
     * A whole audience above the mailbox ceiling is counted in SQL and not
     * enumerated — loading 4,300 leads to prove a number is the request that
     * dies before anything is queued. What the per-lead filtering will remove is
     * then reported as a deferral to the send, not guessed at, and `sendable`
     * comes back null rather than as a zero that reads like a result (D38).
     *
     * @param  array<string, mixed>  $audience
     * @return array{total: int, sendable: int|null, skipped: list<array<string, mixed>>, cooldown: list<int>, remaining_daily: int, sample: Lead|null, confirm_required: bool, threshold: int}
     */
    public function preview(
        MarketingTemplate $template,
        array $audience,
        User $actor,
        bool $ignoreCooldown,
        bool $mayBeLarge,
        int $threshold,
    ): array {
        if ($mayBeLarge) {
            $total = $this->resolver->count($audience, $actor);

            if ($total > $threshold) {
                return [
                    'total' => $total,
                    'sendable' => null,
                    'skipped' => [],
                    'cooldown' => [],
                    'remaining_daily' => -1,
                    'sample' => $this->resolver->firstMailableIn($audience, $actor),
                    'confirm_required' => true,
                    'threshold' => $threshold,
                ];
            }
        }

        $plan = $this->inspectAudience($template, $audience, $actor, $ignoreCooldown);

        return [
            'total' => $plan['total'],
            'sendable' => $plan['sendable'],
            'skipped' => $plan['skipped'],
            'cooldown' => $plan['cooldown'],
            'remaining_daily' => $plan['remaining_daily'],
            'sample' => $plan['sample'],
            // Decided from this method's own count, never from what the page
            // believes: a re-posted request cannot talk its way past the confirm.
            'confirm_required' => $mayBeLarge && $plan['total'] > $threshold,
            'threshold' => $threshold,
        ];
    }

    /**
     * Decide every recipient's fate in one pass.     *
     * The four lookups below are batched on purpose: counting a lead's history
     * row by row is what turns a 400-lead selection into 1,600 queries and a
     * PHP timeout on shared hosting.
     *
     * @param  Collection<int, Lead>  $leads
     * @param  Collection<int, LeadFollowup>  $followups  keyed by lead id
     * @return array{rows: list<array<string, mixed>>, sendable: int, sendable_count: int, skipped: list<array{lead_id: int|null, email: string, reason: string, name: string}>, cooldown: list<int>, remaining_daily: int}
     */
    private function evaluate(Collection $leads, ?int $templateId, User $actor, bool $ignoreCooldown, ?Collection $followups = null): array
    {
        $followups ??= collect();
        $emails = $leads->map(fn (Lead $lead) => MarketingCampaignRecipient::lower($lead->email))
            ->filter()
            ->values();

        // Channel-scoped: a number that replied STOP shares no column with an
        // address, and the day it could is the day a WhatsApp opt-out starts
        // silencing a customer's invoices.
        $suppressed = MarketingSuppression::query()
            ->where('channel', MarketingSuppression::CHANNEL_EMAIL)
            ->whereIn('email', $emails)
            ->pluck('email')
            ->flip();

        $cooldownSince = now()->subHours((int) config('marketing.cooldown_hours', 24));

        $recentlyMailed = MarketingCampaignRecipient::query()
            ->where('marketing_template_id', $templateId)
            ->where('status', MarketingCampaignRecipient::STATUS_SENT)
            ->where('sent_at', '>=', $cooldownSince)
            ->whereIn('lead_id', $leads->pluck('id'))
            ->distinct()
            ->pluck('lead_id')
            ->flip();

        $leadCap = (int) config('marketing.per_lead_cap', 0);
        $recentlyMailedAny = $leadCap > 0 ? $this->overCapLeads($leads, $actor, $leadCap) : collect();

        $remainingDaily = $this->remainingDailyBudget($actor);

        $rows = [];
        $skipped = [];
        $cooldown = [];
        $seen = [];

        foreach ($leads as $lead) {
            $email = MarketingCampaignRecipient::lower($lead->email);

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped[] = ['lead_id' => $lead->id, 'email' => (string) $lead->email, 'reason' => MarketingCampaignRecipient::SKIP_INVALID_EMAIL, 'name' => $lead->name];

                continue;
            }

            if (isset($seen[$email])) {
                $skipped[] = ['lead_id' => $lead->id, 'email' => $email, 'reason' => MarketingCampaignRecipient::SKIP_DUPLICATE, 'name' => $lead->name];

                continue;
            }

            if (isset($suppressed[$email])) {
                $skipped[] = ['lead_id' => $lead->id, 'email' => $email, 'reason' => MarketingCampaignRecipient::SKIP_SUPPRESSED, 'name' => $lead->name];

                continue;
            }

            if ($templateId !== null && isset($recentlyMailed[$lead->id]) && ! $ignoreCooldown) {
                $cooldown[] = $lead->id;
                $skipped[] = ['lead_id' => $lead->id, 'email' => $email, 'reason' => MarketingCampaignRecipient::SKIP_COOLDOWN, 'name' => $lead->name];

                continue;
            }

            if ($leadCap > 0 && isset($recentlyMailedAny[$lead->id])) {
                $skipped[] = ['lead_id' => $lead->id, 'email' => $email, 'reason' => MarketingCampaignRecipient::SKIP_LEAD_CAP, 'name' => $lead->name];

                continue;
            }

            // The budget is spent in selection order. Silently dropping the tail
            // is reported, not hidden: the modal and the campaign counters both
            // say how many were capped.
            if ($remainingDaily !== null && $remainingDaily <= 0) {
                $skipped[] = ['lead_id' => $lead->id, 'email' => $email, 'reason' => MarketingCampaignRecipient::SKIP_DAILY_CAP, 'name' => $lead->name];

                continue;
            }

            $seen[$email] = true;

            if ($remainingDaily !== null) {
                $remainingDaily--;
            }

            $rows[] = [
                'lead' => $lead,
                'email' => $email,
                'followup_id' => $followups->get($lead->id)?->id,
                'merge' => $this->payloadFor($lead, $followups->get($lead->id), $actor),
            ];
        }

        $count = count($rows);

        return [
            'rows' => $rows,
            'sendable' => $count,
            'sendable_count' => $count,
            'skipped' => $skipped,
            'cooldown' => $cooldown,
            'remaining_daily' => $remainingDaily ?? -1,
        ];
    }

    /**
     * @param  list<array{lead: Lead, email: string, followup_id: int|null, merge: array<string, string>}>  $rows
     */
    private function insertRecipients(MarketingCampaign $campaign, array $rows, ?int $templateId): void
    {
        $now = now();

        $values = [];

        foreach ($rows as $row) {
            $values[] = [
                'marketing_campaign_id' => $campaign->id,
                'marketing_template_id' => $templateId,
                'lead_id' => $row['lead']->id,
                'lead_followup_id' => $row['followup_id'] ?? null,
                'email' => $row['email'],
                'name' => (string) $row['lead']->name,
                'merge_payload' => json_encode($row['merge'], JSON_UNESCAPED_UNICODE),
                'status' => MarketingCampaignRecipient::STATUS_PENDING,
                'attempts' => 0,
                'unsubscribe_token' => \Illuminate\Support\Str::random(48),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($values, 500) as $chunk) {
            DB::table('marketing_campaign_recipients')->insert($chunk);
        }
    }

    /**
     * @return array<string, string>
     */
    private function payloadFor(Lead $lead, ?LeadFollowup $followup, User $actor): array
    {
        return $this->renderer->payload($lead, $followup, $actor);
    }

    /**
     * The follow-ups a send was caused by, keyed by lead so evaluate() can look
     * one up as it walks the selection.
     *
     * The map arrives as lead id => follow-up id: which follow-up belongs to
     * which lead is a decision about the request, not about the mail, and the
     * rows have to be loaded in one query either way.
     *
     * @param  array<int, int>  $followupIdsByLead
     * @return Collection<int, LeadFollowup>
     */
    private function followupsFor(array $followupIdsByLead): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $followupIdsByLead))));

        if ($ids === []) {
            return collect();
        }

        // followup->user feeds {{host_*}} / assigned_to merge values, and the lead
        // is already loaded by the caller, so only the user side needs eagering.
        return LeadFollowup::query()
            ->with('user')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('lead_id');
    }

    /**
     * A send caused by follow-ups rather than by someone ticking leads: every
     * recipient row keeps the follow-up that produced it (D21), and its merge
     * payload is built from that row, so {{meeting_link}} is the link for the
     * meeting this particular lead was invited to.
     *
     * Nothing leaves the application here. The caller owns the transaction
     * (D20) — follow-up rows and recipient rows commit together, and only then
     * may a message be dispatched, because a rolled-back follow-up whose invite
     * still went out is worse than no invite at all.
     *
     * @param  list<int>  $leadIds
     * @param  array<int, int>  $followupIdsByLead
     * @param  array<string, mixed>  $extraAudience
     * @return array{campaign: MarketingCampaign, sendable: int, skipped: list<array<string, mixed>>, cooldown: list<int>, remaining_daily: int}
     */
    public function followupSend(
        MarketingTemplate $template,
        array $leadIds,
        array $followupIdsByLead,
        User $actor,
        string $name,
        array $extraAudience = [],
        bool $ignoreCooldown = false,
    ): array {
        $audience = array_merge(
            ['lead_ids' => array_values(array_unique(array_filter(array_map('intval', $leadIds))))],
            $extraAudience,
        );

        $campaign = MarketingCampaign::create([
            'name' => $name,
            'kind' => MarketingCampaign::KIND_FOLLOWUP,
            'marketing_template_id' => $template->id,
            'template_snapshot' => $template->snapshot(),
            'audience' => $audience,
            'status' => MarketingCampaign::STATUS_DRAFT,
            'created_by' => $actor->id,
        ]);

        $result = $this->prepare($campaign, $actor, [
            'ignore_cooldown' => $ignoreCooldown,
            'followup_ids' => $followupIdsByLead,
        ]);

        return array_merge($result, ['campaign' => $campaign]);
    }

    /**
     * One run of a recurring definition.
     *
     * The run is its own campaign row with its own snapshot and its own
     * counters (D22) — reopening the parent would rewrite last week's report
     * every Monday. The audience is re-resolved here, which is the whole point
     * of a segment-based cadence: Monday's list is Monday's leads.
     *
     * Nothing is mailed by this method. The child leaves in `sending`, and the
     * next `marketing:send` tick drains it under the mailbox budget like any
     * other large send.
     */
    public function startRecurringRun(MarketingCampaign $definition, User $actor): MarketingCampaign
    {
        $cap = (int) config('marketing.recurring_max_per_run', 500);

        $run = MarketingCampaign::create([
            'name' => $definition->name.' — '.now()->format('d M Y'),
            'kind' => MarketingCampaign::KIND_CAMPAIGN,
            // No snapshot copied: prepare() freezes the template as it is today,
            // so editing the copy fixes next week's mail instead of last
            // month's mistake.
            'marketing_template_id' => $definition->marketing_template_id,
            'audience' => $definition->audience,
            'status' => MarketingCampaign::STATUS_DRAFT,
            'parent_campaign_id' => $definition->id,
            'open_tracking' => $definition->open_tracking,
            'click_tracking' => $definition->click_tracking,
            // Charged to whoever set the cadence, not to whoever happens to run
            // cron — that is what makes the per-sender daily cap mean something
            // for an unattended send (D25).
            'created_by' => $definition->created_by,
        ]);

        $this->prepare($run, $actor, ['recipient_limit' => $cap]);

        $run->forceFill([
            'notes' => sprintf(
                'Run of "%s" (%s) on %s.',
                $definition->name,
                $definition->recurrenceLabel() ?: 'recurring',
                now()->format('d M Y H:i'),
            ),
        ])->save();

        return $run;
    }

    /**
     * Deliver inline when the whole selection fits inside the request, and close
     * the campaign. Anything larger stays `sending` for cron to drain, so a
     * half-inline send can never report "Sent" while rows were still queued.
     */
    public function drainSmall(MarketingCampaign $campaign, int $sendable): bool
    {
        if ($sendable <= 0 || $sendable > (int) config('marketing.sync_send_max', 3)) {
            return false;
        }

        app(MarketingDispatcher::class)->run(
            MarketingCampaignRecipient::claim($sendable, [$campaign->id])
        );

        $this->complete($campaign);

        return true;
    }

    /**
     * Leads already at their global ceiling inside the cap window.
     *
     * @param  Collection<int, Lead>  $leads
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function overCapLeads(Collection $leads, User $actor, int $cap): Collection
    {
        $since = now()->subDays((int) config('marketing.per_lead_cap_days', 7));

        return MarketingCampaignRecipient::query()
            ->where('status', MarketingCampaignRecipient::STATUS_SENT)
            ->where('sent_at', '>=', $since)
            ->whereIn('lead_id', $leads->pluck('id'))
            ->groupBy('lead_id')
            ->havingRaw('count(*) >= ?', [$cap])
            ->pluck('lead_id')
            ->flip();
    }

    /**
     * Sends this actor may still make today. Null = unlimited (admins, or the
     * cap switched off) so the caller does not have to special-case them twice.
     */
    private function remainingDailyBudget(User $actor): ?int
    {
        $cap = (int) config('marketing.per_user_daily_cap', 0);

        if ($cap <= 0 || $actor->isAdmin()) {
            return null;
        }

        $used = MarketingCampaignRecipient::query()
            ->where('status', MarketingCampaignRecipient::STATUS_SENT)
            ->where('sent_at', '>=', now()->startOfDay())
            ->whereIn('marketing_campaign_id', function ($query) use ($actor) {
                $query->select('id')->from('marketing_campaigns')->where('created_by', $actor->id);
            })
            ->count();

        return max(0, $cap - $used);
    }

    /**
     * Recompute every counter from the rows and close the campaign.
     *
     * Only an in-flight send can be concluded. A `draft` or `scheduled` row has
     * no recipients yet, so "no rows left" is trivially true for it — without
     * this guard every cron tick would report an unsent campaign as delivered.
     */
    public function complete(MarketingCampaign $campaign): MarketingCampaign
    {
        if ($campaign->status !== MarketingCampaign::STATUS_SENDING) {
            return $campaign;
        }

        $campaign->refreshCounters();

        $remaining = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $campaign->id)
            ->whereIn('status', [MarketingCampaignRecipient::STATUS_PENDING, MarketingCampaignRecipient::STATUS_SENDING])
            ->count();

        if ($remaining === 0) {
            $campaign->forceFill([
                'status' => MarketingCampaign::STATUS_SENT,
                'completed_at' => now(),
            ])->save();
        }

        return $campaign;
    }
}
