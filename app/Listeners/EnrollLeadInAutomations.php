<?php

namespace App\Listeners;

use App\Events\FollowupCompleted;
use App\Events\LeadCreated;
use App\Events\LeadStatusChanged;
use App\Models\Automation;
use App\Models\Lead;
use App\Services\AutomationService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one place triggers turn into enrollments.
 *
 * Nothing here sends anything: it opens a row with a due_at and lets the tick
 * decide when the first step runs. That keeps the request path free of SMTP and
 * keeps a rolled-back write from producing a message.
 *
 * A failure in this listener must not break the screen the person is using, so
 * each handler logs and moves on — an automation that silently stopped enrolling
 * is reported by the `automation:status` health command, not by a stack trace on
 * a lead form.
 */
class EnrollLeadInAutomations
{
    public function __construct(private readonly AutomationService $automations)
    {
    }

    public function onLeadCreated(LeadCreated $event): void
    {
        $this->consider(Automation::TRIGGER_LEAD_CREATED, $event->lead, ['user_id' => $event->userId]);
    }

    public function onLeadStatusChanged(LeadStatusChanged $event): void
    {
        $this->consider(Automation::TRIGGER_LEAD_STATUS_CHANGED, $event->lead, [
            'from' => $event->from,
            'to' => $event->to,
            'user_id' => $event->userId,
        ]);
    }

    public function onFollowupCompleted(FollowupCompleted $event): void
    {
        $lead = $event->followup->lead;

        if ($lead === null) {
            return;
        }

        $this->consider(Automation::TRIGGER_FOLLOWUP_COMPLETED, $lead, [
            'followup_id' => $event->followup->id,
            'followup_type' => (string) $event->followup->followup_type,
            'user_id' => $event->userId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function consider(string $trigger, Lead $lead, array $context): void
    {
        try {
            $this->automations->consider($trigger, $lead, $context);
        } catch (Throwable $e) {
            Log::warning('Automation enrollment skipped', [
                'trigger' => $trigger,
                'lead_id' => $lead->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
