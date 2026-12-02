<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WaConversation;
use App\Policies\Concerns\BasePolicy;

/**
 * Who may read and change a WhatsApp thread.
 *
 * Every record-level check delegates to WaConversation::scopeVisibleTo() with an
 * id lookup instead of restating the rule. The inbox list and the thread view
 * must agree about visibility or a chat can be read by URL that never appeared in
 * the list — and two copies of one rule are how those gaps get made.
 *
 * Admin bypasses all of this through Gate::before.
 */
class WaConversationPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->permitted($user, 'whatsapp.view');
    }

    public function view(User $user, WaConversation $conversation): bool
    {
        return $this->visible($user, $conversation);
    }

    /**
     * Answering a customer needs the thread visible and the right to send.
     */
    public function send(User $user, WaConversation $conversation): bool
    {
        return $this->visible($user, $conversation) && $user->can('whatsapp.send');
    }

    /**
     * Handing a chat to somebody else, or changing its status, tags and notes.
     *
     * Own threads are editable by their owner; moving someone else's chat is
     * `whatsapp.manage`, which is the difference between a shared inbox and a
     * tool where any salesperson can reassign a colleague's conversation.
     */
    public function update(User $user, WaConversation $conversation): bool
    {
        if (! $this->visible($user, $conversation)) {
            return false;
        }

        return $user->can('whatsapp.assign')
            || (int) $conversation->assignee_id === (int) $user->id
            || (int) $conversation->created_by === (int) $user->id;
    }

    /**
     * Move a chat onto — or off — another person.
     *
     * Claiming a chat for yourself stays inside `update`, because picking work up
     * from a shared queue is what the queue exists for. Pointing a thread at a
     * colleague is a manager call: an employee who could reassign could hand their
     * own workload to whoever is least likely to notice.
     */
    public function reassign(User $user, WaConversation $conversation): bool
    {
        return $this->visible($user, $conversation) && $user->can('whatsapp.manage');
    }

    public function delete(User $user, WaConversation $conversation): bool
    {
        return $user->can('whatsapp.manage');
    }

    private function visible(User $user, WaConversation $conversation): bool
    {
        return WaConversation::query()
            ->visibleTo($user)
            ->whereKey($conversation->getKey())
            ->exists();
    }
}
