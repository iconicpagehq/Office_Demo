<?php

use App\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Employee KYC permissions for an already-seeded database.
 *
 * Every employee gets their own submission, so the self-service half goes to all
 * non-admin roles. The review console is deliberately narrow: `kyc.manage` (which
 * document types are mandatory) is an HR-manager decision, not an HR-staff one.
 * Admin needs no grant — Gate::before already answers yes.
 *
 * Mirrors the grants in Database\Seeders\RolePermissionSeeder, which is what a
 * fresh install runs.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const EMPLOYEE_PERMISSIONS = ['my_kyc.view', 'my_kyc.submit'];

    /**
     * @var array<string, list<string>>
     */
    private const CONSOLE_GRANTS = [
        'hr' => ['kyc.view', 'kyc.verify'],
        'hr_manager' => ['kyc.view', 'kyc.verify', 'kyc.manage'],
    ];

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $names = self::EMPLOYEE_PERMISSIONS;

        foreach (self::CONSOLE_GRANTS as $list) {
            $names = array_merge($names, $list);
        }

        foreach (array_unique($names) as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => Rbac::GUARD]);
        }

        foreach (Rbac::ROLES as $roleName) {
            if (in_array($roleName, [Rbac::ADMIN_ROLE, Rbac::CLIENT_REPORTING_ROLE], true)) {
                continue;
            }

            $role = Role::where('name', $roleName)->where('guard_name', Rbac::GUARD)->first();
            $role?->givePermissionTo(self::EMPLOYEE_PERMISSIONS);
        }

        foreach (self::CONSOLE_GRANTS as $roleName => $permissions) {
            $role = Role::where('name', $roleName)->where('guard_name', Rbac::GUARD)->first();
            $role?->givePermissionTo($permissions);
        }

        // The console is not up for grabs by any other role, whatever the Roles
        // screen happened to tick before this module existed.
        $console = array_unique(array_merge(...array_values(self::CONSOLE_GRANTS)));

        foreach (Role::where('guard_name', Rbac::GUARD)->whereNotIn('name', array_keys(self::CONSOLE_GRANTS))->get() as $role) {
            $held = $role->permissions->pluck('name')->intersect($console)->values()->all();

            if ($held !== []) {
                $role->revokePermissionTo($held);
            }
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $names = array_unique(array_merge(
            self::EMPLOYEE_PERMISSIONS,
            array_merge(...array_values(self::CONSOLE_GRANTS))
        ));

        foreach (Role::where('guard_name', Rbac::GUARD)->get() as $role) {
            $held = $role->permissions->pluck('name')->intersect($names)->values()->all();

            if ($held !== []) {
                $role->revokePermissionTo($held);
            }
        }

        Permission::whereIn('name', $names)->delete();

        $registrar->forgetCachedPermissions();
    }
};
