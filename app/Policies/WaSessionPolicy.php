<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WaSession;
use App\Policies\Concerns\BasePolicy;

/**
 * Rights over the connection's own record.
 *
 * Reading is open to anyone with `whatsapp.view`, because the hub has to say
 * out loud when the line is down — a rep who does not know the number is offline
 * keeps promising customers callbacks that never come. Nothing readable here is
 * secret: the state, the paired number and the timestamps.
 *
 * Changing it is `whatsapp.pair` and lives in the controller, since the QR and the
 * reconnect button are the two controls that can put a different phone in charge
 * of the office's identity.
 */
class WaSessionPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('whatsapp.view');
    }

    public function view(User $user, WaSession $session): bool
    {
        return $user->can('whatsapp.view');
    }
}
