<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Every WhatsApp Sales Hub event, in one class.
 *
 * Same reasoning as EmployeeKycNotification: config/notifications.php filters the
 * feed by notification *class*, so nine near-identical classes would each need an
 * entry in five tiers and a missed one hides the notification silently. The
 * payload's `type` carries the event.
 */
class WaHubNotification extends Notification
{
    use Queueable;

    public const MESSAGE_RECEIVED = 'wa_message_received';
    public const UNKNOWN_CONTACT = 'wa_unknown_contact';
    public const CHAT_ASSIGNED = 'wa_chat_assigned';
    public const CHAT_REASSIGNED = 'wa_chat_reassigned';
    public const FOLLOWUP_DUE = 'wa_followup_due';
    public const SEND_FAILED = 'wa_send_failed';
    public const DISCONNECTED = 'wa_disconnected';
    public const CAMPAIGN_COMPLETED = 'wa_campaign_completed';
    public const CAMPAIGN_FAILED = 'wa_campaign_failed';

    /**
     * @param array<string, mixed> $references conversation_id, lead_id, message_id, campaign_id
     */
    public function __construct(
        protected string $type,
        protected string $message,
        protected string $url,
        protected array $references = []
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return array_merge([
            'type' => $this->type,
            'message' => $this->message,
            'url' => $this->url,
        ], $this->references);
    }
}
