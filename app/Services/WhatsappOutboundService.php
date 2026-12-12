<?php

namespace App\Services;

use App\Jobs\SendWhatsappMessage;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Support\WaAttachment;
use App\Support\WaPhone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Queues a WhatsApp message to a lead.
 *
 * The seam InvoiceWhatsappService proved, without the PDF: build the row, then
 * hand the network hop to the worker. Nothing in here talks to the gateway, so
 * a rule, a screen button and a campaign all go through the same queue, the same
 * `wa_messages` log and the gateway's own rate limits — which is the only set of
 * limits on this box that WhatsApp itself cannot see through.
 *
 * The thread is bound here rather than when the send is acknowledged. A queued
 * row is what the inbox has to show while there is no worker running on this
 * box, and a chat list that only learned about an outbound message after the
 * gateway answered would look like the office never replied.
 */
class WhatsappOutboundService
{
    public function __construct(private readonly WaConversationService $threads)
    {
    }

    /**
     * @return WaMessage|null null when there is no usable number or no body
     */
    public function queueLeadMessage(Lead $lead, string $body, ?int $userId = null, ?string $source = null): ?WaMessage
    {
        $phone = WaPhone::normalize($lead->phone);
        $body = Str::limit(trim($body), (int) config('whatsapp.max_body_length', 4096), '');

        if ($phone === null || $body === '') {
            return null;
        }

        $message = WaMessage::create([
            'session_key' => \App\Models\WaSession::resolveSessionKeyForUser($userId),
            'owner_user_id' => $userId,
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'message_type' => WaMessage::TYPE_TEXT,
            'phone' => $phone,
            'body' => $body,
            'status' => WaMessage::STATUS_QUEUED,
            'sent_by' => $userId,
        ]);

        $this->threads->register($message);

        $message = SendWhatsappMessage::dispatchNowSafely($message->id) ?? $message;

        // user_id is required on the timeline, so an unattended send with no
        // attributable owner leaves the activity to the step log instead.
        if ($userId !== null) {
            LeadActivity::create([
                'lead_id' => $lead->id,
                'user_id' => $userId,
                'activity_type' => 'whatsapp_sent',
                'description' => 'Sent WhatsApp'.($source ? " ({$source})" : '').': '.Str::limit($body, 90),
                'old_value' => null,
                'new_value' => $phone,
            ]);
        }

        return $message;
    }

    /**
     * An inbox reply: the thread is the anchor, the lead is whatever it carries.
     *
     * A human answering a customer is not a campaign, so a number's opt-out flag
     * does not block this — replying to the person who wrote in is their own
     * consent. What it does block is a half-filled template going out: see
     * `renderTemplate()`.
     */
    public function queueConversationMessage(
        WaConversation $conversation,
        string $body,
        ?int $userId = null,
        ?int $replyToId = null,
        ?string $source = null,
    ): ?WaMessage {
        $body = Str::limit(trim($body), (int) config('whatsapp.max_body_length', 4096), '');

        if ($body === '') {
            return null;
        }

        if (str_contains($body, '{{')) {
            $lead = $conversation->lead_id !== null ? Lead::query()->find($conversation->lead_id) : null;
            $sender = $userId !== null ? User::query()->find($userId) : null;
            $body = WaTemplate::fillText($body, WaTemplate::contextFor($lead, $conversation, $sender));
        }

        $ownerId = $conversation->owner_user_id ?? $userId;
        $sessionKey = $conversation->session_key ?: \App\Models\WaSession::resolveSessionKeyForUser($ownerId);

        $message = WaMessage::create([
            'session_key' => $sessionKey,
            'owner_user_id' => $ownerId,
            'conversation_id' => $conversation->id,
            'lead_id' => $conversation->lead_id,
            'direction' => WaMessage::DIRECTION_OUT,
            'message_type' => WaMessage::TYPE_TEXT,
            'phone' => $conversation->phone,
            'jid' => $conversation->jid,
            'body' => $body,
            'status' => WaMessage::STATUS_QUEUED,
            'reply_to_id' => $replyToId,
            'sent_by' => $userId,
        ]);

        $this->threads->register($message);

        $message = SendWhatsappMessage::dispatchNowSafely($message->id) ?? $message;

        $this->logOnLeadTimeline($message, $body, $userId, $source);

        return $message;
    }

    /**
     * A file from the composer, stored before the network hop.
     *
     * @return WaMessage|null null when the body and the file are both empty
     */
    public function queueConversationMedia(
        WaConversation $conversation,
        UploadedFile $file,
        string $caption = '',
        ?int $userId = null,
        ?int $replyToId = null,
        ?string $source = null,
    ): ?WaMessage {
        $attachment = WaAttachment::store($file, 'wa/conv/'.$conversation->id);
        $caption = Str::limit(trim($caption), 1024, '');

        $ownerId = $conversation->owner_user_id ?? $userId;
        $sessionKey = $conversation->session_key ?: \App\Models\WaSession::resolveSessionKeyForUser($ownerId);

        $message = WaMessage::create([
            'session_key' => $sessionKey,
            'owner_user_id' => $ownerId,
            'conversation_id' => $conversation->id,
            'lead_id' => $conversation->lead_id,
            'direction' => WaMessage::DIRECTION_OUT,
            'message_type' => WaMessage::typeForMedia($attachment['mime']),
            'phone' => $conversation->phone,
            'jid' => $conversation->jid,
            'body' => $caption,
            'media_path' => $attachment['path'],
            'media_name' => $attachment['name'],
            'media_mime' => $attachment['mime'],
            'media_size' => $attachment['size'],
            'status' => WaMessage::STATUS_QUEUED,
            'reply_to_id' => $replyToId,
            'sent_by' => $userId,
        ]);

        $this->threads->register($message);

        $message = SendWhatsappMessage::dispatchNowSafely($message->id) ?? $message;

        $this->logOnLeadTimeline($message, $caption === '' ? 'File: '.$attachment['name'] : $caption.' · '.$attachment['name'], $userId, $source);

        return $message;
    }

    /**
     * Send a failed message again, with the same text and the same number.
     *
     * Only a row that never left can be retried: re-queuing something WhatsApp has
     * already acknowledged would put a second copy in front of the customer, which
     * is the one mistake a retry button must never make.
     */
    public function retry(WaMessage $message, ?int $userId = null): ?WaMessage
    {
        if ($message->status !== WaMessage::STATUS_FAILED || $message->direction !== WaMessage::DIRECTION_OUT) {
            return null;
        }

        if ($message->hasMedia() && ! WaAttachment::exists($message->media_path)) {
            return null;
        }

        $message->forceFill([
            'status' => WaMessage::STATUS_QUEUED,
            'error' => null,
            'sent_by' => $userId ?? $message->sent_by,
        ])->save();

        $this->threads->refreshSnapshot($message);

        $message = SendWhatsappMessage::dispatchNowSafely($message->id) ?? $message;

        return $message;
    }

    /**
     * Fill a saved message against a thread, or say which placeholders it cannot.
     *
     * Refusing is deliberate. "Hi {{name}}, thanks for your interest in {{company}}"
     * reaching a customer is a worse outcome than the sender being told to pick a
     * different snippet, and the composer can show the blanks before the send.
     *
     * @return array{body: string, unresolved: list<string>}
     */
    public function renderTemplate(WaTemplate $template, WaConversation $conversation, ?int $userId = null): array
    {
        $context = WaTemplate::contextFor($conversation->lead, $conversation, $userId !== null ? User::find($userId) : null);

        return [
            'body' => $template->render($context),
            'unresolved' => $template->unresolved($context),
        ];
    }

    /**
     * The lead timeline only when there is a lead to write about.
     */
    private function logOnLeadTimeline(WaMessage $message, string $description, ?int $userId, ?string $source): void
    {
        if ($userId === null || $message->lead_id === null) {
            return;
        }

        LeadActivity::query()->create([
            'lead_id' => $message->lead_id,
            'user_id' => $userId,
            'activity_type' => 'whatsapp_sent',
            'description' => ($source ? ucfirst($source).' WhatsApp: ' : 'WhatsApp: ').Str::limit($description, 90),
            'old_value' => null,
            'new_value' => $message->phone,
        ]);
    }
}
