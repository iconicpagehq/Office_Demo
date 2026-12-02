<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\MarketingSuppression;
use App\Models\User;
use App\Models\WaCampaign;
use App\Models\WaCampaignLog;
use App\Models\WaCampaignRecipient;
use App\Models\WaContact;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Support\WaPhone;
use Illuminate\Support\Str;

/**
 * Turns an audience into recipient rows, and recipient rows into queued messages.
 *
 * The two steps are separate on purpose. Building is the moment a name stops being
 * a filter and becomes a person who is about to be messaged, so it is where consent
 * gets checked, duplicates get refused and the count a manager approved is frozen.
 * Sending is the boring part that may be interrupted, resumed or retried, and reads
 * only what building already decided.
 *
 * Nothing here talks to WhatsApp. A send is handed to WhatsappOutboundService, so a
 * campaign goes through the same queue, the same wa_messages log and the same
 * gateway rate limits as a human typing in the inbox — which is the only pacing
 * WhatsApp cannot tell the difference between.
 */
class WaCampaignService
{
    /** Rows one tick will hand to the queue: bounded by the clock, not the list. */
    public const BATCH_LIMIT = 20;

    public function __construct(
        private readonly MarketingAudienceResolver $audience,
        private readonly WhatsappOutboundService $outbound,
    ) {
    }

    /**
     * What a filter would produce, before anything is written.
     *
     * The breakdown is shown instead of a single reassuring total, because the
     * difference between "612 matched" and "411 reachable, 180 opted out, 21
     * suppressed" is exactly the information a person needs before agreeing to
     * send anything.
     *
     * @param  array<string, mixed>  $audience
     * @return array<string, int>
     */
    public function preview(array $audience, User $user): array
    {
        $leads = $this->audience->query($audience, $user)->get(['id', 'name', 'phone']);

        $breakdown = [
            'matched' => $leads->count(),
            'reachable' => 0,
            'invalid_number' => 0,
            'opted_out' => 0,
            'suppressed' => 0,
            'duplicate' => 0,
        ];

        $seen = [];

        foreach ($leads as $lead) {
            $reason = $this->refusalFor((string) $lead->phone, $lead->id, $seen);

            if ($reason === null) {
                $breakdown['reachable']++;
            } else {
                $breakdown[$reason]++;
            }
        }

        return $breakdown;
    }

    /**
     * Freeze the audience into `wa_campaign_recipients`.
     *
     * Skipped contacts are written as rows rather than dropped. A campaign report
     * that only counts the sendable cannot answer the question a manager actually
     * asks afterwards — "the list was 600, why did it send 380?"
     *
     * Idempotent by the unique (campaign, phone) key, so a double-click on
     * Schedule cannot message anyone twice.
     *
     * @return array{added: int, skipped: int}
     */
    public function buildRecipients(WaCampaign $campaign, User $user): array
    {
        $leads = $this->audience
            ->query((array) $campaign->audience, $user)
            ->orderBy('leads.id')
            ->get(['id', 'name', 'phone', 'company']);

        $added = 0;
        $skipped = 0;
        $seen = [];
        $existing = WaCampaignRecipient::query()
            ->where('wa_campaign_id', $campaign->id)
            ->pluck('phone')
            ->all();

        foreach ($leads as $lead) {
            $digits = WaPhone::normalize($lead->phone);
            $reason = $this->refusalFor((string) $lead->phone, $lead->id, $seen, $existing);

            // A skipped row is filed under whatever the CRM holds as that person's
            // number, even when it is not sendable: the report has to be able to
            // name who it refused, and "lead #412" is the only identifier left.
            $identity = $digits ?? Str::limit(preg_replace('/\s+/', ' ', trim((string) $lead->phone)) ?: 'lead-'.$lead->id, 20, '');

            $payload = [
                'wa_campaign_id' => $campaign->id,
                'phone' => $identity,
                'lead_id' => $lead->id,
                'name' => Str::limit((string) $lead->name, 120, ''),
            ];

            if ($reason !== null) {
                $skipped++;
                $this->record($campaign, $payload, WaCampaignRecipient::STATUS_SKIPPED, $reason);

                continue;
            }

            $added++;
            $this->record($campaign, $payload, WaCampaignRecipient::STATUS_PENDING, null);
        }

        $campaign->refreshCounters();
        WaCampaignLog::record($campaign, 'audience_built', "{$added} to send, {$skipped} skipped.", $user->id);

        return ['added' => $added, 'skipped' => $skipped];
    }

    /**
     * Send one bounded batch.
     *
     * @return int how many rows left the pending state
     */
    public function dispatchBatch(WaCampaign $campaign): int
    {
        $campaign->refreshCounters();

        if ($this->budgetLeft($campaign) < 1) {
            WaCampaignLog::record($campaign, 'cap_reached', 'Daily limit reached; the rest waits for tomorrow.');

            return 0;
        }

        $limit = min((int) config('whatsapp.campaign_max_per_tick', self::BATCH_LIMIT), $this->budgetLeft($campaign));
        $rows = WaCampaignRecipient::claim((int) $campaign->id, $limit);

        if ($rows === []) {
            return 0;
        }

        if ($campaign->started_at === null) {
            $campaign->forceFill(['started_at' => now(), 'status' => WaCampaign::STATUS_RUNNING])->save();
        }

        $handled = 0;
        $body = (string) $campaign->body_snapshot;

        foreach ($rows as $recipient) {
            // The campaign must not know who the audience became: a number can
            // reply STOP between building the list and the tick that reaches it.
            if ($this->refusedAtSendTime($recipient)) {
                $recipient->markSkipped(WaCampaignRecipient::SKIP_OPTED_OUT);
                $handled++;

                continue;
            }

            $lead = $recipient->lead_id !== null ? Lead::query()->find($recipient->lead_id) : null;

            // No conversation is passed: a broadcast has no thread to borrow a
            // display name from, and inventing one would let the copy address a
            // person by a name WhatsApp announced for somebody else.
            $context = array_merge(
                (array) $campaign->variables_snapshot,
                WaTemplate::contextFor($lead),
            );

            $unresolved = $this->unresolvedIn($body, $context);

            if ($unresolved !== []) {
                // Better one angry log line than a hundred customers reading
                // "Hi {{name}}".
                $recipient->markFailed('Cannot send with unfilled fields: '.implode(', ', $unresolved).'.');
                $handled++;

                continue;
            }

            $message = $this->queue($campaign, $lead, $this->fill($body, $context));

            if ($message === null) {
                $recipient->markFailed('The lead behind this row is gone, or the body came out empty.');
            } else {
                $recipient->markQueued($message);
            }

            $handled++;
        }

        $campaign->refreshCounters();

        return $handled;
    }

    /**
     * Fold the message log into the report, then close the campaign if it is done.
     *
     * Completion is decided from the rows, never from a counter the job carries
     * in memory, so a worker killed mid-batch leaves a campaign that is still
     * `running` and therefore still dispatchable.
     */
    public function reconcile(WaCampaign $campaign): void
    {
        WaCampaignRecipient::reconcile((int) $campaign->id);
        $campaign->refreshCounters();

        $outstanding = $campaign->recipients()
            ->whereIn('status', [WaCampaignRecipient::STATUS_PENDING, WaCampaignRecipient::STATUS_SENDING])
            ->exists();

        if (! $outstanding && in_array($campaign->status, [WaCampaign::STATUS_RUNNING, WaCampaign::STATUS_SCHEDULED], true)) {
            $campaign->forceFill(['status' => WaCampaign::STATUS_COMPLETED, 'completed_at' => now()])->save();
            WaCampaignLog::record($campaign, 'completed', "Sent {$campaign->sent_count}, failed {$campaign->failed_count}, skipped {$campaign->skipped_count}.");
        }
    }

    public function budgetLeft(WaCampaign $campaign): int
    {
        $cap = max(1, (int) ($campaign->max_per_day ?: config('whatsapp.campaign_daily_cap', 100)));

        $today = WaCampaignRecipient::query()
            ->where('wa_campaign_id', $campaign->id)
            ->whereIn('status', [WaCampaignRecipient::STATUS_SENDING, WaCampaignRecipient::STATUS_SENT])
            ->whereDate('queued_at', now()->toDateString())
            ->count();

        return $cap - $today;
    }

    private function queue(WaCampaign $campaign, ?Lead $lead, string $body): ?WaMessage
    {
        if ($lead === null) {
            return null;
        }

        return $this->outbound->queueLeadMessage($lead, $body, $campaign->created_by, 'campaign '.$campaign->id);
    }

    /**
     * @param  array<string, string>  $context
     * @return list<string>
     */
    private function unresolvedIn(string $body, array $context): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $body, $matches);

        return array_values(array_diff(array_unique($matches[1] ?? []), array_keys($context)));
    }

    /**
     * @param  array<string, string>  $context
     */
    private function fill(string $body, array $context): string
    {
        return preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            static fn (array $m): string => isset($context[$m[1]]) ? (string) $context[$m[1]] : $m[0],
            $body,
        ) ?? '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(WaCampaign $campaign, array $payload, string $status, ?string $reason): void
    {
        $existing = WaCampaignRecipient::query()
            ->where('wa_campaign_id', $campaign->id)
            ->where('phone', (string) $payload['phone'])
            ->first();

        // Rebuilding an audience must not rewrite history: a row that was sent,
        // failed or cancelled stays exactly as the send left it, or the report
        // starts disagreeing with wa_messages about what actually went out.
        if ($existing !== null && ! in_array($existing->status, [WaCampaignRecipient::STATUS_PENDING, WaCampaignRecipient::STATUS_SKIPPED], true)) {
            return;
        }

        $attributes = [
            'lead_id' => $payload['lead_id'] ?? null,
            'name' => $payload['name'] ?? null,
            'status' => $status,
            'skip_reason' => $reason,
        ];

        if ($existing !== null) {
            $existing->forceFill($attributes)->save();

            return;
        }

        WaCampaignRecipient::query()->create($attributes + [
            'wa_campaign_id' => $campaign->id,
            'phone' => (string) $payload['phone'],
        ]);
    }

    /**
     * Why this lead cannot receive the message, or null when it can.
     *
     * Order matters and is the same order the send will use, so the preview count
     * and the real run cannot disagree: unusable number, then consent, then the
     * shared suppression list, then a repeat of the same number in one audience.
     *
     * @param  list<string>  $seen
     * @param  list<string>  $alreadyStored
     */
    private function refusalFor(string $rawPhone, int $leadId, array &$seen, array $alreadyStored = []): ?string
    {
        $digits = WaPhone::normalize($rawPhone);

        if ($digits === null) {
            return WaCampaignRecipient::SKIP_INVALID_NUMBER;
        }

        $variants = WaPhone::matchVariants($digits);
        $optedOut = WaContact::query()
            ->whereIn('phone', $variants)
            ->whereNotNull('opted_out_at')
            ->exists();

        if ($optedOut || MarketingSuppression::isPhoneSuppressed($digits)) {
            return WaCampaignRecipient::SKIP_OPTED_OUT;
        }

        if (in_array($digits, $seen, true) || in_array($digits, $alreadyStored, true)) {
            return WaCampaignRecipient::SKIP_DUPLICATE;
        }

        $seen[] = $digits;

        return null;
    }

    private function refusedAtSendTime(WaCampaignRecipient $recipient): bool
    {
        $digits = WaPhone::normalize((string) $recipient->phone);

        if ($digits === null) {
            return true;
        }

        return WaContact::query()
                ->whereIn('phone', WaPhone::matchVariants($digits))
                ->whereNotNull('opted_out_at')
                ->exists()
            || MarketingSuppression::isPhoneSuppressed($digits);
    }
}
