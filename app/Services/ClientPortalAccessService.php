<?php

namespace App\Services;

use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Throwable;

final class ClientPortalAccessService
{
    public function isClientReportingUser(User $user): bool
    {
        return $user->hasRole(Rbac::CLIENT_REPORTING_ROLE);
    }

    /**
     * @return BelongsToMany<\App\Models\Customer, $this>
     */
    public function eligibleCustomers(User $user): BelongsToMany
    {
        return $user->portalCustomers()
            ->where('customers.status', 'active')
            ->where('customers.portal_enabled', true)
            ->orderBy('customers.name');
    }

    public function canAccess(User $user): bool
    {
        if (! $user->is_active || ! $this->isClientReportingUser($user)) {
            return false;
        }

        try {
            if (! $user->hasPermissionTo('client_reporting.view')) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        return $this->eligibleCustomers($user)->exists();
    }

    /**
     * @return list<int>
     */
    public function eligibleCustomerIds(User $user): array
    {
        return $this->eligibleCustomers($user)
            ->pluck('customers.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
