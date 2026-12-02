<?php

namespace App\Events;

use App\Models\LeadFollowup;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A follow-up was marked done — the "they actually replied/showed up" signal a
 * drip sequence needs in order to stop nagging.
 */
class FollowupCompleted
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly LeadFollowup $followup,
        public readonly ?int $userId = null,
    ) {
    }
}
