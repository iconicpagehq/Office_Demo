<?php

namespace App\Services;

use App\Models\Automation;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepLog;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Models\WaTemplate;
use App\Support\AutomationWindow;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one step of one enrollment, then moves it along.
 *
 * One step per tick per lead, deliberately: a tick that walks a whole sequence
 * would send day-0, day-3 and day-7 mails in the same second the moment a `wait`
 * row came due, and the mailbox ceiling exists to stop exactly that.
 *
 * A guard that says *no* is a skipped step, and the sequence continues — a lead
 * already mailed with this template still gets the follow-up that was scheduled
 * for them. A guard that says *enough* (contact cap, template gone, rule paused)
 * stops the enrollment, because continuing would keep poking someone who has
 * already had their share.
 */
class AutomationStepRunner
{
    public function __construct(
        private readonly AutomationService $automations,
        private readonly MarketingCampaignService $campaigns,
        private readonly MarketingTemplateRenderer $renderer,
        private readonly WhatsappOutboundService $whatsapp,
    ) {
    }

    /**
     * @return string one of: continued | waited | sent | skipped | stopped | completed | deferred | failed
     */
    public function advance(AutomationEnrollment $enrollment): string
    {
        $automation = $enrollment->automation;
        $lead = $enrollment->lead;

        if ($automation === null || $lead === null) {
            $enrollment->markStopped(AutomationEnrollment::STOP_LEAD_GONE);

            return 'stopped';
        }

        if ($automation->status !== Automation::STATUS_ACTIVE) {
            $enrollment->markStopped(AutomationEnrollment::STOP_RULE_PAUSED);

            return 'stopped';
        }

        if ($enrollment->started_at === null) {
            $enrollment->forceFill(['started_at' => now()])->save();
        }

        $step = $automation->stepAt($enrollment->step_index);

        if ($step === null) {
            $enrollment->markCompleted();
            $this->touch($automation);

            return 'completed';
        }

        try {
            return $this->runStep($automation, $enrollment, $lead, $step);
        } catch (Throwable $e) {
            $enrollment->retry($e->getMessage());

            // Written alongside the retry, not instead of it: the timeline is where
            // a rep looks to ask "why did nothing happen on day 3", and an error
            // that only exists in laravel.log answers nothing.
            AutomationStepLog::record(
                $enrollment,
                (string) ($step['type'] ?? 'unknown'),
                AutomationStepLog::OUTCOME_FAILED,
                null,
                'This step could not run: '.Str::limit($e->getMessage(), 200),
            );

            $this->touch($automation);

            Log::error('Automation step failed', [
                'automation_id' => $automation->id,
                'enrollment_id' => $enrollment->id,
                'step_index' => $enrollment->step_index,
                'type' => $step['type'] ?? '?',
                'error' => $e->getMessage(),
            ]);

            return 'failed';
        }
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function runStep(Automation $automation, AutomationEnrollment $e, Lead $lead, array $step): string
    {
        $actor = $automation->creator;

        if ($actor === null) {
            $automation->markPaused('The person who created this rule no longer exists.');
            $e->markStopped(AutomationEnrollment::STOP_CREATOR_GONE);

            return 'stopped';
        }

        return match ($step['type']) {
            Automation::STEP_WAIT => $this->wait($e, (int) $step['hours']),
            Automation::STEP_STOP_IF => $this->stopIf($e, $lead, $step),
            Automation::STEP_CREATE_FOLLOWUP => $this->createFollowup($automation, $e, $lead, $actor, $step),
            Automation::STEP_SEND_EMAIL => $this->sendEmail($automation, $e, $lead, $actor, $step),
            Automation::STEP_SEND_WHATSAPP => $this->sendWhatsapp($automation, $e, $lead, $actor, $step),
            default => $this->unknown($e, $step),
        };
    }

    private function wait(AutomationEnrollment $e, int $hours): string
    {
        $until = AutomationWindow::now()->addHours($hours);

        AutomationStepLog::record($e, Automation::STEP_WAIT, AutomationStepLog::OUTCOME_DEFERRED, null, "Waiting {$hours}h before the next step.");

        // The wait is consumed here and the *next* step is what waits: advancing
        // the pointer and pushing due_at forward is one write, and it means a
        // row with a past due_at still runs its step exactly once.
        $e->advance($until);
        $this->touch($e->automation);

        return 'waited';
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function stopIf(AutomationEnrollment $e, Lead $lead, array $step): string
    {
        if ($this->matches($lead, (string) $step['field'], (string) $step['operator'], (string) $step['value'])) {
            AutomationStepLog::record($e, Automation::STEP_STOP_IF, AutomationStepLog::OUTCOME_DONE, null, 'Condition matched: stopping the sequence.');
            $e->markStopped(AutomationEnrollment::STOP_CONDITION_MET);
            $this->touch($e->automation);

            return 'stopped';
        }

        AutomationStepLog::record($e, Automation::STEP_STOP_IF, AutomationStepLog::OUTCOME_DONE, null, 'Condition did not match.');
        $e->advance();

        return 'continued';
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function createFollowup(Automation $automation, AutomationEnrollment $e, Lead $lead, User $actor, array $step): string
    {
        $days = max(1, (int) $step['days']);
        $ownerId = $lead->assigned_to ?? $actor->id;

        $followup = LeadFollowup::create([
            'lead_id' => $lead->id,
            'user_id' => $ownerId,
            'followup_date' => now()->addDays($days)->setTime(10, 0),
            'followup_type' => $step['followup_type'],
            'agenda' => 'Follow-up set by automation: '.$automation->name,
            'description' => 'Created automatically after step '.($e->step_index + 1).' of the rule "'.$automation->name.'".',
            'status' => 'pending',
        ]);

        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $ownerId,
            'activity_type' => 'followup_scheduled',
            'description' => 'Follow-up scheduled by automation: '.ucfirst((string) $step['followup_type']).' on '.$followup->followup_date->format('d M Y'),
            'old_value' => null,
            'new_value' => $followup->followup_date->toDateTimeString(),
        ]);

        AutomationStepLog::record(
            $e,
            Automation::STEP_CREATE_FOLLOWUP,
            AutomationStepLog::OUTCOME_DONE,
            null,
            'Follow-up created for '.$followup->followup_date->format('d M Y'),
            'lead_followups',
            $followup->id,
        );

        $e->advance();
        $this->touch($automation);

        return 'continued';
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function sendEmail(Automation $automation, AutomationEnrollment $e, Lead $lead, User $actor, array $step): string
    {
        if (! $this->readyToSend($automation, $e, $lead, 'email')) {
            return $this->outcomeOf($e);
        }

        $template = MarketingTemplate::query()->find((int) $step['template_id']);

        if ($template === null || ! $template->is_active) {
            $this->stopForMissingTemplate($automation, $e, 'email');

            return 'stopped';
        }

        if (! (bool) config('marketing.enabled', false)) {
            return $this->deferWhileSwitchedOff($e, 'email');
        }

        // One recipient row through the one gate every other send uses: this is
        // what makes "a sequence cannot mail a suppressed lead" a property of the
        // engine rather than a promise in a comment.
        $result = $this->campaigns->followupSend(
            $template,
            [$lead->id],
            [],
            $actor,
            'Automation: '.$automation->name.' → step '.($e->step_index + 1),
        );

        $campaign = $result['campaign'];

        if ($result['sendable'] < 1) {
            $skip = $result['skipped'][0]['reason'] ?? MarketingCampaignRecipient::SKIP_OUT_OF_SCOPE;

            AutomationStepLog::record(
                $e,
                Automation::STEP_SEND_EMAIL,
                AutomationStepLog::OUTCOME_SKIPPED,
                'email',
                MarketingCampaignRecipient::skipReasonWords($skip),
                'marketing_campaigns',
                $campaign->id,
            );
        } else {
            AutomationStepLog::record(
                $e,
                Automation::STEP_SEND_EMAIL,
                AutomationStepLog::OUTCOME_QUEUED,
                'email',
                'Queued with the marketing send.',
                'marketing_campaigns',
                $campaign->id,
            );
        }

        $e->advance();
        $this->touch($automation);

        return 'continued';
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function sendWhatsapp(Automation $automation, AutomationEnrollment $e, Lead $lead, User $actor, array $step): string
    {
        if (! $this->readyToSend($automation, $e, $lead, 'whatsapp')) {
            return $this->outcomeOf($e);
        }

        $template = WaTemplate::query()->find((int) $step['wa_template_id']);

        if ($template === null || trim((string) $template->body) === '') {
            $this->stopForMissingTemplate($automation, $e, 'whatsapp');

            return 'stopped';
        }

        if (! (bool) config('whatsapp.enabled', false)) {
            return $this->deferWhileSwitchedOff($e, 'whatsapp');
        }

        if (MarketingSuppression::isPhoneSuppressed($lead->phone)) {
            AutomationStepLog::record(
                $e,
                Automation::STEP_SEND_WHATSAPP,
                AutomationStepLog::OUTCOME_SKIPPED,
                'whatsapp',
                'This number asked not to be messaged.',
            );
            $e->advance();
            $this->touch($automation);

            return 'continued';
        }

        $body = $this->merge(
            (string) $template->body,
            $this->renderer->payload($lead, null, $actor),
        );

        $message = $this->whatsapp->queueLeadMessage(
            $lead,
            $body,
            $actor->id,
            'automation: '.$automation->name,
        );

        if ($message === null) {
            AutomationStepLog::record(
                $e,
                Automation::STEP_SEND_WHATSAPP,
                AutomationStepLog::OUTCOME_SKIPPED,
                'whatsapp',
                'This lead has no usable WhatsApp number.',
            );
            $e->advance();
            $this->touch($automation);

            return 'continued';
        }

        AutomationStepLog::record(
            $e,
            Automation::STEP_SEND_WHATSAPP,
            AutomationStepLog::OUTCOME_QUEUED,
            'whatsapp',
            'Queued on the office number.',
            'wa_messages',
            $message->id,
        );

        $e->advance();
        $this->touch($automation);

        return 'continued';
    }

    /**
     * The three questions every outbound step asks, in the order that costs the
     * least: is this contact done being touched, is the channel allowed to speak
     * right now, and is there anything to send.
     */
    private function readyToSend(Automation $automation, AutomationEnrollment $e, Lead $lead, string $channel): bool
    {
        if (! $this->automations->withinContactCap($lead)) {
            $cap = (int) config('automation.contact_cap', 0);

            AutomationStepLog::record(
                $e,
                $channel === 'email' ? Automation::STEP_SEND_EMAIL : Automation::STEP_SEND_WHATSAPP,
                AutomationStepLog::OUTCOME_SKIPPED,
                $channel,
                "This contact has already had {$cap} automated messages recently.",
            );
            $e->markStopped(AutomationEnrollment::STOP_CONTACT_CAP);
            $this->touch($automation);

            return false;
        }

        $now = AutomationWindow::now();

        if (! AutomationWindow::isOpen($channel, $now)) {
            $opensAt = AutomationWindow::nextOpening($channel, $now);

            AutomationStepLog::record(
                $e,
                $channel === 'email' ? Automation::STEP_SEND_EMAIL : Automation::STEP_SEND_WHATSAPP,
                AutomationStepLog::OUTCOME_DEFERRED,
                $channel,
                'Quiet hours: waiting until '.$opensAt->format('d M H:i').'.',
            );
            $e->defer($opensAt);
            $this->touch($automation);

            return false;
        }

        return true;
    }

    private function deferWhileSwitchedOff(AutomationEnrollment $e, string $channel): string
    {
        $retry = AutomationWindow::now()->addMinutes((int) config('automation.retry_after_minutes', 30));

        AutomationStepLog::record(
            $e,
            $channel === 'email' ? Automation::STEP_SEND_EMAIL : Automation::STEP_SEND_WHATSAPP,
            AutomationStepLog::OUTCOME_DEFERRED,
            $channel,
            $channel === 'email' ? 'Email marketing is switched off.' : 'WhatsApp is switched off.',
        );

        // Deferred, not stopped: the switch is temporary and a sequence that
        // quietly died because someone flipped MARKETING_ENABLED for an hour is a
        // sequence nobody notices until the follow-ups never went out.
        $e->defer($retry);
        $this->touch($e->automation);

        return 'deferred';
    }

    private function stopForMissingTemplate(Automation $automation, AutomationEnrollment $e, string $channel): void
    {
        AutomationStepLog::record(
            $e,
            $channel === 'email' ? Automation::STEP_SEND_EMAIL : Automation::STEP_SEND_WHATSAPP,
            AutomationStepLog::OUTCOME_SKIPPED,
            $channel,
            'The template this step uses is gone or inactive.',
        );
        $e->markStopped(AutomationEnrollment::STOP_NO_TEMPLATE);
        $this->touch($automation);
    }

    private function outcomeOf(AutomationEnrollment $e): string
    {
        return match ($e->status) {
            AutomationEnrollment::STATUS_STOPPED => 'stopped',
            default => 'deferred',
        };
    }

    private function unknown(AutomationEnrollment $e, array $step): string
    {
        // Only reachable if a step type is added to the model without a handler,
        // and it is better to say so than to mail nothing and call it done.
        $e->markFailed('No handler for step type '.($step['type'] ?? '?'));
        AutomationStepLog::record($e, (string) ($step['type'] ?? 'unknown'), AutomationStepLog::OUTCOME_FAILED, null, 'Unsupported step type.');

        return 'failed';
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function merge(string $text, array $payload): string
    {
        $keys = array_map(static fn (string $key): string => '{{'.$key.'}}', array_keys($payload));

        // Plain substitution, never a template engine: a snippet that could
        // evaluate {{ config('...') }} would turn the template list into code.
        return str_replace($keys, array_values($payload), $text);
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function matches(Lead $lead, string $field, string $operator, string $value): bool
    {
        $actual = match ($field) {
            'status' => (string) $lead->status,
            'source' => (string) $lead->source,
            'days_since_created' => (string) (int) now()->diffInDays($lead->created_at ?? now(), false),
            'days_since_activity' => (string) $this->daysSinceActivity($lead),
            'has_pending_followup' => $lead->pendingFollowups()->exists() ? '1' : '0',
            default => null,
        };

        if ($actual === null) {
            return false;
        }

        $wanted = array_map('trim', explode(',', Str::lower($value)));

        if ($field === 'has_pending_followup') {
            // A bool field gets "Yes/No" from the editor, not a magic 1.
            $wanted = [in_array($value, ['1', 'true', 'yes', 'on'], true) ? '1' : '0'];
        }

        $left = Str::lower($actual);

        return match ($operator) {
            'eq' => $left === ($wanted[0] ?? ''),
            'neq' => $left !== ($wanted[0] ?? ''),
            'in' => in_array($left, $wanted, true),
            'not_in' => ! in_array($left, $wanted, true),
            'gt' => (float) $actual > (float) $value,
            'lt' => (float) $actual < (float) $value,
            default => false,
        };
    }

    private function daysSinceActivity(Lead $lead): int
    {
        $last = $lead->activities()->latest('created_at')->value('created_at');

        return $last === null ? 9999 : (int) now()->diffInDays($last, false);
    }

    private function touch(?Automation $automation): void
    {
        $automation?->forceFill(['last_run_at' => now()])->saveQuietly();
    }
}
