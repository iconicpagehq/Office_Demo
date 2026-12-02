<?php

namespace App\Events;

use App\Models\Lead;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A lead moved between statuses. Lead::recordStatusChange() is the only writer of
 * status history, so this event cannot be bypassed by a screen that "just updates
 * the column".
 */
class LeadStatusChanged
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Lead $lead,
        public readonly string $from,
        public readonly string $to,
        public readonly ?int $userId = null,
    ) {
    }
}
