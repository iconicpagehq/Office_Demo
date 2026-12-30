<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\User;
use App\Rbac\AuditLogger;
use App\Rbac\Rbac;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class ClientPortalProvisioningService
{
    public function __construct(private readonly UserManagementService $userManagement)
    {
    }

    /** First free username built from a person's name: riya.sharma, riya.sharma2, ... */
    public function suggestUsername(string $name): string
    {
        $base = rtrim(substr(Str::slug($name, '.'), 0, 55), '.') ?: 'client';
        if (strlen($base) < 3) {
            $base .= '.client';
        }

        $username = $base;
        for ($n = 2; User::query()->whereRaw('LOWER(username) = ?', [$username])->exists(); $n++) {
            $username = $base.$n;
        }

        return $username;
    }

    /**
     * Give a customer their default portal user if they have none. The username
     * comes from the customer's name. They can only sign in while the
     * customer's portal is enabled.
     */
    public function ensureUser(Customer $customer): ?User
    {
        $roleExists = Role::query()
            ->where('name', Rbac::CLIENT_REPORTING_ROLE)
            ->where('guard_name', Rbac::GUARD)
            ->exists();

        if (! $roleExists || $customer->portalUsers()->exists()) {
            return null;
        }

        $name = trim((string) $customer->name) ?: 'Client';

        return $this->createUser($customer, [
            'name' => $name,
            'username' => $this->suggestUsername($name),
        ]);
    }

    public function createUser(Customer $customer, array $data): User
    {
        $username = Str::lower(trim($data['username']));

        if (User::query()->whereRaw('LOWER(username) = ?', [$username])->exists()) {
            throw ValidationException::withMessages([
                'username' => 'This username is already taken.',
            ]);
        }

        $role = Role::query()
            ->where('name', Rbac::CLIENT_REPORTING_ROLE)
            ->where('guard_name', Rbac::GUARD)
            ->firstOrFail();

        $user = DB::transaction(function () use ($customer, $data, $username, $role) {
            $user = User::create([
                'name' => trim($data['name']),
                'username' => $username,
                'password' => config('client_portal.default_password'),
                'is_active' => true,
            ]);

            $user->assignRbacRole($role);
            $customer->portalUsers()->attach($user->getKey());

            return $user;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        AuditLogger::record('portal_user_created', 'client_reporting', $customer->getKey(), null, [
            'user_id' => $user->getKey(),
            'username' => $user->username,
        ]);

        return $user;
    }

    public function attachExistingUser(Customer $customer, User $user): void
    {
        if (! $user->is_active || ! $user->hasRole(Rbac::CLIENT_REPORTING_ROLE)) {
            throw ValidationException::withMessages([
                'user_id' => 'Only active client reporting users can be attached.',
            ]);
        }

        if ($customer->portalUsers()->whereKey($user->getKey())->exists()) {
            return;
        }

        DB::transaction(fn () => $customer->portalUsers()->attach($user->getKey()));

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        AuditLogger::record('portal_user_attached', 'client_reporting', $customer->getKey(), null, [
            'user_id' => $user->getKey(),
        ]);
    }

    public function detachUser(Customer $customer, User $user): void
    {
        DB::transaction(fn () => $customer->portalUsers()->detach($user->getKey()));

        AuditLogger::record('portal_user_detached', 'client_reporting', $customer->getKey(), [
            'user_id' => $user->getKey(),
        ], null);
    }

    public function setUserActive(Customer $customer, User $user, bool $active): void
    {
        $wasActive = (bool) $user->is_active;
        $this->userManagement->setActive($user, $active);

        AuditLogger::record('portal_user_status_changed', 'client_reporting', $customer->getKey(), [
            'user_id' => $user->getKey(),
            'is_active' => $wasActive,
        ], [
            'user_id' => $user->getKey(),
            'is_active' => $active,
        ]);
    }

    public function setPortalEnabled(Customer $customer, bool $enabled): void
    {
        $wasEnabled = (bool) $customer->portal_enabled;
        $customer->forceFill(['portal_enabled' => $enabled])->save();

        AuditLogger::record('customer_portal_status_changed', 'client_reporting', $customer->getKey(), [
            'portal_enabled' => $wasEnabled,
        ], [
            'portal_enabled' => $enabled,
        ]);
    }
}
