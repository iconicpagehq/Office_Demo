<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Support\WaPhone;
use Illuminate\Support\Facades\DB;

/**
 * Owns the thread behind a number.
 *
 * Every write that creates or changes a conversation goes through here — the
 * webhook, the composer, the campaign dispatcher and the lead screen. Two of
 * those run concurrently on this box (a webhook and a queue worker), so the
 * "find or make one" step is written to survive a collision instead of trusting
 * a lookup: the unique index on `phone` decides, and the loser re-reads.
 */
class WaConversationService
{
    /**
     * The thread for a normalised number, created if this is the first contact.
     *
     * @param array{jid?: string|null, lead_id?: int|null, contact_id?: int|null, created_by?: int|null} $context
     */
    public function resolve(string $digits, array $context = []): WaConversation
    {
        $ownerId = $context['owner_user_id'] ?? $context['created_by'] ?? null;
        $sessionKey = (string) ($context['session_key'] ?? \App\Models\WaSession::resolveSessionKeyForUser($ownerId ? (int) $ownerId : null));
        if ($sessionKey === '') {
            $sessionKey = 'default';
        }

        $existing = WaConversation::query()
            ->where('session_key', $sessionKey)
            ->where('phone', $digits)
            ->first();

        if ($existing !== null) {
            return $this->applyContext($existing, $context);
        }

        try {
            $conversation = WaConversation::query()->create(array_merge([
                'session_key' => $sessionKey,
                'phone' => $digits,
                'status' => WaConversation::STATUS_OPEN,
            ], array_filter($context, static fn ($value) => $value !== null)));
        } catch (\Illuminate\Database\UniqueConstraintViolationException $race) {
            // Another writer made it between the read and the insert. Theirs wins;
            // the row is identical apart from what we were about to set.
            $conversation = WaConversation::query()
                ->where('session_key', $sessionKey)
                ->where('phone', $digits)
                ->first();

            if ($conversation === null) {
                throw $race;
            }
        }

        return $this->applyContext($conversation, $context);
    }

    /**
     * Fill in only what is still missing.
     *
     * A thread's assignee and status are a human's decision, so an inbound
     * message must not reset them; but a lead that was created after the thread
     * opened should still find its history, so an empty link does get filled.
     */
    private function applyContext(WaConversation $conversation, array $context): WaConversation
    {
        $changes = [];

        if (! empty($context['jid']) && $conversation->jid !== $context['jid']) {
            $changes['jid'] = $context['jid'];
        }

        if (empty($conversation->contact_id) && ! empty($context['contact_id'])) {
            $changes['contact_id'] = $context['contact_id'];
        }

        if (empty($conversation->lead_id) && ! empty($context['lead_id'])) {
            $changes['lead_id'] = $context['lead_id'];
        }

        // An unassigned thread with a known owner is a thread nobody will answer.
        if (empty($conversation->assignee_id)) {
            $owner = ! empty($context['lead_id'])
                ? Lead::query()->find($context['lead_id'])?->assigned_to
                : null;

            if ($owner !== null) {
                $changes['assignee_id'] = $owner;
            }
        }

        if ($changes !== []) {
            $conversation->forceFill($changes)->save();
        }

        return $conversation;
    }

    /**
     * Attach a message row to its thread and refresh what the chat list reads.
     *
     * Called after the message exists, so the snapshot and the message can never
     * disagree about which row is newest.
     */
    public function register(WaMessage $message, ?string $pushName = null): WaConversation
    {
        $digits = $message->phone;
        $lead = $message->lead_id !== null ? Lead::query()->find($message->lead_id) : null;

        $contact = $this->touchContact($digits, $message->jid, $pushName, $lead);

        $conversation = $this->resolve($digits, [
            'session_key' => $message->session_key ?: 'default',
            'owner_user_id' => $message->owner_user_id ?? $message->sent_by,
            'jid' => $message->jid,
            'lead_id' => $lead?->id,
            'contact_id' => $contact?->id,
        ]);

        if ($message->conversation_id !== $conversation->id) {
            $message->forceFill(['conversation_id' => $conversation->id])->save();
        }

        // One transaction: a thread whose last-message snapshot points at a row
        // that does not know it is the last one is the kind of inconsistency that
        // shows up as a chat list with a blank line, weeks later.
        DB::transaction(function () use ($conversation, $message): void {
            $conversation->applyLastMessage($message);

            if ($message->direction === WaMessage::DIRECTION_IN) {
                $conversation->countUnread();
            }
        });

        return $conversation;
    }

    /**
     * The contact row beside the thread, with the name WhatsApp gave us.
     *
     * @return WaContact|null null when the number is not usable at all
     */
    private function touchContact(string $digits, ?string $jid, ?string $pushName, ?Lead $lead): ?WaContact
    {
        $contact = WaContact::resolve($digits, ['jid' => $jid, 'push_name' => $pushName]);

        if ($contact === null) {
            return null;
        }

        $contact->recordSeen($pushName, $jid);

        if ($contact->lead_id === null && $lead !== null) {
            $contact->forceFill(['lead_id' => $lead->id])->save();
        }

        return $contact;
    }

    /**
     * Move the chat list's status tick with a delivery receipt.
     *
     * Only for the row the list is actually showing: rewriting the snapshot from
     * an older message would roll the preview back to a message from last week.
     */
    public function refreshSnapshot(WaMessage $message): void
    {
        if ($message->conversation_id === null) {
            return;
        }

        $conversation = WaConversation::query()->find($message->conversation_id);

        if ($conversation === null || (int) $conversation->last_message_id !== (int) $message->id) {
            return;
        }

        $conversation->forceFill([
            'last_message_status' => $message->status,
            'last_message_at' => $message->sent_at ?: $message->created_at,
        ])->save();
    }

    /**
     * Match a number to the CRM.
     *
     * Lead first, because that is the record the sales team works from and the
     * existing transport already matched on it. A customer is the fallback, and
     * only marks the contact — inventing a lead from an incoming message would
     * fill the pipeline with duplicates of people who are already accounts.
     */
    public function matchLead(string $digits): ?Lead
    {
        $variants = WaPhone::matchVariants($digits);

        return Lead::query()
            ->whereRaw(WaPhone::digitsSql('phone').' in ('.implode(',', array_fill(0, count($variants), '?')).')', $variants)
            ->latest('id')
            ->first();
    }

    public function matchCustomer(string $digits): ?Customer
    {
        $variants = WaPhone::matchVariants($digits);

        return Customer::query()
            ->whereRaw(WaPhone::digitsSql('phone').' in ('.implode(',', array_fill(0, count($variants), '?')).')', $variants)
            ->latest('id')
            ->first();
    }

    /**
     * Point a thread at a lead by hand, and take the lead's owner with it when
     * nobody has claimed the chat yet.
     */
    public function linkLead(WaConversation $conversation, ?Lead $lead): void
    {
        $conversation->forceFill([
            'lead_id' => $lead?->id,
            'assignee_id' => $conversation->assignee_id ?: $lead?->assigned_to,
        ])->save();

        // Backfill the messages already filed under that lead but predating the
        // thread, so the inbox shows the whole history rather than from today.
        WaMessage::query()
            ->where('conversation_id', null)
            ->where('phone', $conversation->phone)
            ->update(['conversation_id' => $conversation->id]);
    }
}
