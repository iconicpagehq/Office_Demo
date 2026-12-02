<?php

namespace App\Services;

use App\Models\Automation;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepLog;
use App\Models\Lead;
use App\Models\MarketingSuppression;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Decides who joins a rule, and when a rule stops being allowed to run.
 *
 * Two invariants hold this class together. Every audience question goes through
 * MarketingAudienceResolver (D18) — an automation that resolved its own lead
 * query would be the eighth way to leak a manager's book of business. And every
 * send goes through the campaign service or the WhatsApp queue (D §"nothing new
 * may call a mailer"), so cooldown, suppression and the mailbox budget cannot be
 * stepped around by wearing a rule instead of a button.
 */
class AutomationService
{
    public function __construct(private readonly MarketingAudienceResolver $resolver)
    {
    }

    /**
     * Enroll a lead in every active rule listening for this trigger.
     *
     * @param  array<string, mixed>  $context
     */
    public function consider(string $trigger, Lead $lead, array $context = []): int
    {
        if (! (bool) config('automation.enabled', false)) {
            return 0;
        }

        $automations = Automation::query()
            ->where('status', Automation::STATUS_ACTIVE)
            ->where('trigger', $trigger)
            ->orderBy('id')
            ->get();

        if ($automations->isEmpty()) {
            return 0;
        }

        $enrolled = 0;

        foreach ($automations as $automation) {
            if ($this->open($automation, $lead, $context)) {
                $enrolled++;
            }
        }

        return $enrolled;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function open(Automation $automation, Lead $lead, array $context): bool
    {
        $actor = $automation->creator;

        if ($actor === null) {
            // The rule mails under someone's scope and cap. With nobody left to
            // charge it to, running it would be a send with no owner — pause it
            // and say why, exactly as the recurring campaign runner does.
            $automation->markPaused('The person who created this rule no longer exists.');

            return false;
        }

        $entryKey = $automation->entryKeyFor($automation->trigger, $context);

        if (! $automation->matchesTriggerConfig($context)) {
            return false;
        }

        if (! $this->mayEnter($automation, $lead, $entryKey)) {
            return false;
        }

        if (! $this->inAudience($automation, $lead, $actor)) {
            return false;
        }

        try {
            DB::transaction(function () use ($automation, $lead, $entryKey, $context): void {
                $this->supersedeActiveRuns($automation, $lead, $entryKey);

                AutomationEnrollment::create([
                    'automation_id' => $automation->id,
                    'lead_id' => $lead->id,
                    'entry_key' => $entryKey,
                    'step_index' => 0,
                    'status' => AutomationEnrollment::STATUS_PENDING,
                    'due_at' => now(),
                    'context' => ['trigger' => $automation->trigger] + $context,
                ]);
            });
        } catch (QueryException $e) {
            // The unique (automation, lead, entry_key) index is the answer to a
            // tick that overlapped itself. Two PHP processes, one email.
            if ($this->isDuplicateKey($e)) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    private function mayEnter(Automation $automation, Lead $lead, string $entryKey): bool
    {
        $existing = AutomationEnrollment::query()
            ->where('automation_id', $automation->id)
            ->where('lead_id', $lead->id)
            ->orderByDesc('id')
            ->get();

        if ($existing->contains(fn (AutomationEnrollment $e) => in_array($e->status, [
            AutomationEnrollment::STATUS_PENDING,
            AutomationEnrollment::STATUS_RUNNING,
        ], true))) {
            // A lead cannot be mid-sequence in the same rule twice, whatever the
            // entry rule says; the second row would double the messages.
            return $automation->entry_rule === Automation::ENTRY_EVERY_EVENT;
        }

        return match ($automation->entry_rule) {
            Automation::ENTRY_EVERY_EVENT => ! $existing->contains(
                fn (AutomationEnrollment $e) => $e->entry_key === $entryKey,
            ),
            Automation::ENTRY_REJOIN => $this->mayRejoin($automation, $existing),
            default => $existing->isEmpty(),
        };
    }

    private function mayRejoin(Automation $automation, \Illuminate\Support\Collection $existing): bool
    {
        $last = $existing->sortByDesc('id')->first();

        if ($last === null) {
            return true;
        }

        $days = max(1, (int) $automation->rejoin_after_days);
        $finished = $last->finished_at ?? $last->created_at;

        return $finished !== null && $finished->lte(now()->subDays($days));
    }

    /**
     * `every_event` replaces the earlier run instead of racing it: the older
     * enrollment is stopped as superseded so the timeline explains the gap.
     */
    private function supersedeActiveRuns(Automation $automation, Lead $lead, string $entryKey): void
    {
        if ($automation->entry_rule !== Automation::ENTRY_EVERY_EVENT) {
            return;
        }

        AutomationEnrollment::query()
            ->where('automation_id', $automation->id)
            ->where('lead_id', $lead->id)
            ->where('entry_key', '!=', $entryKey)
            ->whereIn('status', [AutomationEnrollment::STATUS_PENDING, AutomationEnrollment::STATUS_RUNNING])
            ->get()
            ->each(fn (AutomationEnrollment $e) => $e->markStopped(AutomationEnrollment::STOP_SUPERSEDED));
    }

    private function inAudience(Automation $automation, Lead $lead, User $actor): bool
    {
        $audience = array_merge((array) $automation->audience, ['lead_ids' => [$lead->id]]);

        try {
            $this->resolver->assertSegmentsUsable((array) ($audience['segment_ids'] ?? []), $actor);
            $this->resolver->assertSegmentsUsable((array) ($audience['exclude_segment_ids'] ?? []), $actor);

            return $this->resolver->query($audience, $actor)->where('leads.id', $lead->id)->exists();
        } catch (AccessDeniedHttpException $e) {
            // A shared segment the owner can no longer read must stop the rule,
            // not widen it. Same call the recurring send makes.
            $automation->markPaused('A segment this rule uses is no longer visible to its owner.');

            return false;
        }
    }

    /**
     * The cross-channel ceiling. Counted from the step log rather than from a
     * counter column because the log is the thing that actually exists.
     */
    public function withinContactCap(Lead $lead): bool
    {
        $cap = (int) config('automation.contact_cap', 0);

        return $cap <= 0 || AutomationStepLog::touchesForLead($lead) < $cap;
    }

    /**
     * Stop the runs that still intend to use a channel the contact closed.
     *
     * An opt-out is honoured here rather than left to the send-time suppression
     * check so the timeline reads "they asked to stop" instead of a lead drifting
     * through four more steps as four silent skips. Only runs with a later step on
     * that channel end: saying STOP on WhatsApp does not cancel a quote the
     * manager still expects to arrive by email.
     *
     * @return list<AutomationEnrollment> the runs that were stopped
     */
    public function stopRunsAwaiting(Lead $lead, string $channel, ?string $note = null): array
    {
        $stepType = $channel === MarketingSuppression::CHANNEL_WHATSAPP
            ? Automation::STEP_SEND_WHATSAPP
            : Automation::STEP_SEND_EMAIL;

        $stopped = [];

        AutomationEnrollment::query()
            ->whereIn('status', [AutomationEnrollment::STATUS_PENDING, AutomationEnrollment::STATUS_RUNNING])
            ->where('lead_id', $lead->id)
            ->with('automation')
            ->get()
            ->each(function (AutomationEnrollment $enrollment) use ($stepType, $channel, $note, &$stopped): void {
                $steps = (array) $enrollment->automation?->steps;

                foreach ($steps as $index => $step) {
                    if ($index < $enrollment->step_index) {
                        continue;
                    }

                    if (($step['type'] ?? null) !== $stepType) {
                        continue;
                    }

                    $enrollment->markStopped(AutomationEnrollment::STOP_OPT_OUT);
                    AutomationStepLog::record(
                        $enrollment,
                        'opt_out',
                        AutomationStepLog::OUTCOME_SKIPPED,
                        $channel,
                        $note ?: 'The contact opted out on this channel.',
                    );
                    $stopped[] = $enrollment;

                    return;
                }
            });

        return $stopped;
    }

    public function isDuplicateKey(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 19
            || str_contains(strtolower($e->getMessage()), 'duplicate entry')
            || str_contains(strtolower($e->getMessage()), 'unique constraint');
    }
}
