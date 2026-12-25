<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WaTemplate;
use App\Policies\Concerns\BasePolicy;

/**
 * Rights over the shared snippet library.
 *
 * Reading is as wide as the inbox: a sender who cannot see the wording has no way
 * to know whether the sentence they are about to paste is the approved one.
 * Writing is the separate `whatsapp.templates` grant, because a template is
 * multiplied by everyone who uses it — an edit here reaches further than any
 * single message sent from the composer.
 *
 * Deletion stays with whoever holds that same grant; the controller additionally
 * refuses a template a campaign has already sent.
 */
class WaTemplatePolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('whatsapp.view') || $user->can('invoices.send');
    }

    public function view(User $user, WaTemplate $template): bool
    {
        return $user->can('whatsapp.view') || $user->can('invoices.send');
    }

    public function create(User $user): bool
    {
        return $user->can('whatsapp.templates');
    }

    public function update(User $user, WaTemplate $template): bool
    {
        return $user->can('whatsapp.templates');
    }

    public function delete(User $user, WaTemplate $template): bool
    {
        return $user->can('whatsapp.templates');
    }
}
