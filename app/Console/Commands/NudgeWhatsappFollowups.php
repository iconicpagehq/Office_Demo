<?php

namespace App\Console\Commands;

use App\Models\LeadFollowup;
use App\Services\NotificationDispatcher;
use Illuminate\Console\Command;

/**
 * Nags about the WhatsApp follow-ups that are due, once each.
 *
 * "Due" is read from followup_date rather than from a flag, so a box that ran no
 * cron for a week still produces the right reminders the moment it wakes up — and
 * `wa_reminded_at` is what stops the next tick from telling the same person about
 * the same call forty times.
 *
 * Only rows that carry a conversation are nudged. A WhatsApp follow-up with no
 * thread to open is a notification with no way to act on it, and the lead profile
 * already shows it.
 */
class NudgeWhatsappFollowups extends Command
{
    protected $signature = 'wa:followups:tick {--dry-run : List what would be sent, notify nobody}';

    protected $description = 'Notify owners whose WhatsApp follow-ups are due';

    public function handle(NotificationDispatcher $notifications): int
    {
        $due = LeadFollowup::query()
            ->where('status', 'pending')
            ->where('followup_type', 'whatsapp')
            ->whereNotNull('wa_conversation_id')
            ->whereNull('wa_reminded_at')
            ->where('followup_date', '<=', now())
            ->with(['user:id,name,is_active', 'conversation:id,phone,contact_id,push_name'])
            ->orderBy('followup_date')
            ->limit(100)
            ->get();

        if ($due->isEmpty()) {
            $this->line('No WhatsApp follow-up is due.');

            return self::SUCCESS;
        }

        foreach ($due as $followup) {
            $conversation = $followup->conversation;

            if ($conversation === null) {
                // The thread was removed; nothing left to open, so stop looking.
                $followup->forceFill(['wa_reminded_at' => now()])->save();

                continue;
            }

            $label = $conversation->displayName().' · '.($followup->followup_date?->diffForHumans() ?? 'due');

            if ($this->option('dry-run')) {
                $this->line('#'.$followup->id.' would remind '.($followup->user?->name ?? 'nobody').' about '.$label);

                continue;
            }

            if ($followup->user === null || ! $followup->user->is_active) {
                $this->line('#'.$followup->id.' skipped — '.$label.' has no active owner.');
                $followup->forceFill(['wa_reminded_at' => now()])->save();

                continue;
            }

            $notifications->waFollowupDue($followup, $conversation);
            $followup->forceFill(['wa_reminded_at' => now()])->save();
            $this->line('#'.$followup->id.' reminded '.($followup->user->name).' about '.$label);
        }

        return self::SUCCESS;
    }
}
