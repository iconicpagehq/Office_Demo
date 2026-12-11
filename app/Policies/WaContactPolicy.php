<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\User;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Policies\Concerns\BasePolicy;

/**
 * Who may read and edit a WhatsApp contact card.
 *
 * There is no separate "contact" audience in this office: a number is either
 * someone's customer they are already chatting with, or it belongs to the shared
 * pool. So reachability reuses the thread rule — if you can see none of this
 * person's chats and they are not linked to a lead you may work, the card is not
 * yours to open. Editing the CRM's own labels is gated one step higher than
 * reading them, and the opt-out flag is the one field that stops a campaign, so
 * it needs whatsapp.manage rather than a plain edit.
 */
class WaContactPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->permittedForModule($user, 'whatsapp.view');
    }

    public function view(User $user, WaContact $contact): bool
    {
        return $user->can('whatsapp.view') && $this->reachable($user, $contact);
    }

    public function update(User $user, WaContact $contact): bool
    {
        return $user->can('whatsapp.send') && $this->reachable($user, $contact);
    }

    /**
     * Turning a number into pipeline paperwork is the act with consequences: it
     * can create a lead, so it needs the same grants the lead screen would ask
     * for rather than only a WhatsApp one.
     */
    public function link(User $user, WaContact $contact): bool
    {
        return $user->can('leads.create') && $this->reachable($user, $contact);
    }

    /**
     * The opt-out flag is the one field that stops a campaign from ever reaching a
     * number, so both setting and clearing it is a manager act, not an editor's.
     */
    public function manageOptOut(User $user, WaContact $contact): bool
    {
        return $user->can('whatsapp.manage');
    }

    private function reachable(User $user, WaContact $contact): bool
    {
        if ($user->can('whatsapp.manage')) {
            return true;
        }

        if ($contact->lead_id !== null && $this->seesLead($user, (int) $contact->lead_id)) {
            return true;
        }

        return WaConversation::query()
            ->where('contact_id', $contact->getKey())
            ->visibleTo($user)
            ->exists();
    }

    private function seesLead(User $user, int $leadId): bool
    {
        return Lead::query()->applyDataScope($user, 'leads')->whereKey($leadId)->exists();
    }
}
