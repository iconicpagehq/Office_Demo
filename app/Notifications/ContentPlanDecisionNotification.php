<?php

namespace App\Notifications;

use App\Models\ContentMonthlyPlan;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class ContentPlanDecisionNotification extends Notification
{
    use Queueable;

    public function __construct(protected ContentMonthlyPlan $plan, protected User $client)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $verb = $this->plan->status === ContentMonthlyPlan::APPROVED ? 'approved' : 'requested changes to';

        return [
            'type'    => 'content_plan_decision',
            'plan_id' => $this->plan->id,
            'message' => "{$this->client->name} {$verb} the {$this->plan->month->format('F Y')} plan for {$this->plan->brand?->name}.",
            'url'     => url('/content/approvals?month=' . $this->plan->month->format('Y-m')),
        ];
    }
}
