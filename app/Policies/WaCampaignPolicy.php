<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WaCampaign;
use App\Policies\Concerns\BasePolicy;

/**
 * Rights over a broadcast — the one WhatsApp feature where a mistake is multiplied.
 *
 * A campaign sends the same sentence to N people from the office's own number, so
 * everything that can start, change or stop that needs `whatsapp.manage`. Reading
 * is open to `whatsapp.view`, because a rep who can see a broadcast going out but
 * not who it went to cannot answer a customer who asks why they were messaged.
 *
 * A campaign that reached anybody may never be deleted, only cancelled: the
 * messages are still on people's phones whatever the CRM does with the rows.
 */
class WaCampaignPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('whatsapp.view');
    }

    public function view(User $user, WaCampaign $campaign): bool
    {
        return $user->can('whatsapp.view');
    }

    public function create(User $user): bool
    {
        return $user->can('whatsapp.manage');
    }

    public function update(User $user, WaCampaign $campaign): bool
    {
        return $user->can('whatsapp.manage');
    }

    public function start(User $user, WaCampaign $campaign): bool
    {
        return $user->can('whatsapp.manage');
    }

    public function pause(User $user, WaCampaign $campaign): bool
    {
        return $user->can('whatsapp.manage');
    }

    public function cancel(User $user, WaCampaign $campaign): bool
    {
        return $user->can('whatsapp.manage');
    }

    /**
     * A campaign that reached anybody stays on the record.
     *
     * Deleting it would remove the only explanation for messages that are still on
     * people's phones, which is a worse outcome than a cluttered list.
     */
    public function delete(User $user, WaCampaign $campaign): bool
    {
        return $user->can('whatsapp.manage') && (int) $campaign->sent_count === 0;
    }
}
