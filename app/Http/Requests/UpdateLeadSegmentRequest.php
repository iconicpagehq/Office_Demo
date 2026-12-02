<?php

namespace App\Http\Requests;

/**
 * Editing a segment is the owner's act, or a share-holder's — someone else's
 * published filter must not quietly change who a campaign mails.
 */
class UpdateLeadSegmentRequest extends StoreLeadSegmentRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $segment = $this->route('segment');

        return $user !== null
            && $user->can('lead_segments.edit')
            && $segment->editableBy($user);
    }
}
