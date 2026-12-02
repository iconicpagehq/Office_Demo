<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WaChatTag;
use App\Policies\Concerns\BasePolicy;

/**
 * The tag vocabulary is shared, so making and breaking it is not.
 *
 * Anyone who may edit a chat can apply an existing tag; only `whatsapp.manage`
 * creates or retires one. A salesperson inventing "price-quote" next week would
 * otherwise split every filter and automation condition that reads "pricing".
 */
class WaChatTagPolicy extends BasePolicy
{
    public function create(User $user): bool
    {
        return $this->permitted($user, 'whatsapp.manage');
    }

    public function delete(User $user, WaChatTag $tag): bool
    {
        return $this->permitted($user, 'whatsapp.manage');
    }
}
