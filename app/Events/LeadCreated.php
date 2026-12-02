<?php

namespace App\Events;

use App\Models\Lead;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A lead entered the CRM. Dispatched after commit, never inside a transaction:
 * an automation enrolling a lead that a rolled-back import discarded would mail
 * somebody who was never added.
 */
class LeadCreated
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Lead $lead,
        public readonly ?int $userId = null,
    ) {
    }
}
