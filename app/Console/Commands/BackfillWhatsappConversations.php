<?php

namespace App\Console\Commands;

use App\Models\WaContact;
use App\Models\WaMessage;
use App\Services\WaConversationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Fold WhatsApp history written before the hub into threads.
 *
 * Rows from before wa_conversations existed carry no conversation_id, so the
 * inbox — which lists threads, not rows — cannot show them even though the
 * office sent or received them. This walks those rows oldest-first through the
 * same WaConversationService the webhook and the composer use, so contacts,
 * owners, snapshots and unread counts come from one code path rather than a
 * second copy that would drift.
 *
 * Safe to re-run: it only ever picks up rows that still have no thread.
 */
class BackfillWhatsappConversations extends Command
{
    protected $signature = 'wa:backfill-conversations
                            {--dry-run : Report how many rows would be folded, write nothing}';

    protected $description = 'Attach WhatsApp messages written before the hub to their conversations';

    public function handle(WaConversationService $threads): int
    {
        $pending = WaMessage::query()
            ->whereNull('conversation_id')
            ->whereNotNull('phone')
            ->count();

        if ($pending === 0) {
            $this->info('Every WhatsApp message already belongs to a conversation.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info("{$pending} message(s) would be folded into conversations.");

            return self::SUCCESS;
        }

        $startedAt = now();
        $phones = [];
        $processed = 0;
        $unreadInbound = 0;

        WaMessage::query()
            ->whereNull('conversation_id')
            ->whereNotNull('phone')
            ->orderBy('id')
            ->chunkById(200, function ($messages) use ($threads, &$phones, &$processed, &$unreadInbound): void {
                foreach ($messages as $message) {
                    $threads->register($message, $message->sender_name);
                    $phones[$message->phone] = true;
                    $processed++;

                    // register() counts inbound lines as unread, which is right:
                    // nobody has opened these threads, because until now they
                    // did not exist. Reporting the number of such rows keeps the
                    // inbox badge an explanation rather than a guess.
                    if ($message->direction === WaMessage::DIRECTION_IN) {
                        $unreadInbound++;
                    }
                }
            });

        $this->alignContactTimestamps(array_keys($phones), $startedAt);

        $this->info("Folded {$processed} message(s) into ".count($phones).' conversation(s).');

        if ($unreadInbound > 0) {
            $this->line("{$unreadInbound} inbound message(s) are unread, so those threads will ask for an answer.");
        }

        return self::SUCCESS;
    }

    /**
     * recordSeen() stamps "now" on the contact, which is right for a live webhook
     * and wrong for a two-day-old row being folded in: the contacts list would
     * claim everybody was last seen this second. For an imported number the truth
     * is its own message span, and "last seen" is the last *inbound* line — a
     * number the office only wrote to was never seen.
     *
     * @param  list<string>  $phones
     */
    private function alignContactTimestamps(array $phones, Carbon $startedAt): void
    {
        if ($phones === []) {
            return;
        }

        $span = WaMessage::query()
            ->selectRaw(
                'phone, MIN(created_at) as first_at, MAX(CASE WHEN direction = ? THEN created_at END) as last_in_at',
                [WaMessage::DIRECTION_IN],
            )
            ->whereIn('phone', $phones)
            ->groupBy('phone')
            ->get();

        foreach ($span as $row) {
            $contact = WaContact::query()->where('phone', $row->phone)->first();

            if ($contact === null || $row->first_at === null) {
                continue;
            }

            $firstAt = Carbon::parse($row->first_at);
            $lastInAt = $row->last_in_at !== null ? Carbon::parse($row->last_in_at) : null;
            $bornHere = $contact->first_seen_at === null || $contact->first_seen_at->gte($startedAt);

            $changes = [];

            if ($contact->first_seen_at === null || $firstAt->lt($contact->first_seen_at)) {
                $changes['first_seen_at'] = $firstAt;
            }

            if ($bornHere) {
                // The "now" that recordSeen just wrote is an artefact of this run.
                $changes['last_seen_at'] = $lastInAt;
            } elseif ($lastInAt !== null && ($contact->last_seen_at === null || $lastInAt->gt($contact->last_seen_at))) {
                $changes['last_seen_at'] = $lastInAt;
            }

            if ($changes !== []) {
                $contact->forceFill($changes)->save();
            }
        }
    }
}
