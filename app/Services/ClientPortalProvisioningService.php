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

    public function createUser(Customer $customer, array $data): User
    {
        $email = Str::lower(trim($data['email']));

        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages([
                'email' => 'A user with this email already exists.',
            ]);
        }

        $role = Role::query()
            ->where('name', Rbac::CLIENT_REPORTING_ROLE)
            ->where('guard_name', Rbac::GUARD)
            ->firstOrFail();

        $user = DB::transaction(function () use ($customer, $data, $email, $role) {
            $user = User::create([
                'name' => trim($data['name']),
                'email' => $email,
                'password' => Str::random(64),
                'is_active' => true,
            ]);

            $user->assignRbacRole($role);
            $customer->portalUsers()->attach($user->getKey());

            return $user;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        AuditLogger::record('portal_user_created', 'client_reporting', $customer->getKey(), null, [
            'user_id' => $user->getKey(),
            'email' => $user->email,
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
