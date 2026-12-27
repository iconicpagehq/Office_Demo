<?php

namespace App\Notifications;

use App\Models\ContentMonthlyPlan;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** In-portal notice to client users. No email, by design. */
class ContentPlanSentNotification extends Notification
{
    use Queueable;

    public function __construct(protected ContentMonthlyPlan $plan)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type'    => 'content_plan_sent',
            'plan_id' => $this->plan->id,
            'message' => "The {$this->plan->month->format('F Y')} content plan for {$this->plan->brand?->name} is ready for your approval.",
            'url'     => url('/portal/content-approvals'),
        ];
    }
}
