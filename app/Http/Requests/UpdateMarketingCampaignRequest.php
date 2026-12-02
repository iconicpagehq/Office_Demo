<?php

namespace App\Http\Requests;

/**
 * Re-saving a campaign that has not started yet.
 *
 * The rules are identical to the wizard's on purpose: a draft edited on Tuesday
 * has to be as valid as a draft created on Tuesday, and two rule sets is how a
 * scheduled send ends up with an audience nobody confirmed.
 */
class UpdateMarketingCampaignRequest extends StoreMarketingCampaignRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('email_marketing.edit') ?? false;
    }
}
