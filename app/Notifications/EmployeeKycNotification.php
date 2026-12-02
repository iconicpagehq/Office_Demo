<?php

namespace App\Notifications;

use App\Models\EmployeeKyc;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * One KYC status change, told to either the employee or the people who review.
 *
 * A single class carries every KYC event because the feed policy in
 * config/notifications.php filters by notification class, not by payload: nine
 * near-identical classes would each have to be registered in five tiers, and a
 * missed entry silently hides the notification behind the bell filter.
 */
class EmployeeKycNotification extends Notification
{
    use Queueable;

    public function __construct(
        protected EmployeeKyc $kyc,
        protected string $type,
        protected string $message,
        protected string $url
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->type,
            'employee_kyc_id' => $this->kyc->id,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }
}
