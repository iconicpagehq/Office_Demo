<?php

use App\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Automation permissions.
 *
 * `sales` gets view only. A campaign needs a human to press send; a rule mails
 * on its own, forever, so the bar for creating one is higher than the bar for
 * running one — the same reasoning that keeps email_marketing.delete off the
 * sales role and whatsapp.pair off everyone but admin.
 */
return new class extends Migration
{
    private const GRANTS = [
        'admin' => [
            'automations.view', 'automations.create', 'automations.edit',
            'automations.pause', 'automations.delete',
        ],
        'sales_manager' => [
            'automations.view', 'automations.create', 'automations.edit', 'automations.pause',
        ],
        'sales' => [
            'automations.view',
        ],
    ];

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $names = [];
        foreach (self::GRANTS as $list) {
            foreach ($list as $name) {
                $names[$name] = $name;
            }
        }

        foreach (array_keys($names) as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => Rbac::GUARD]);
        }

        foreach (self::GRANTS as $roleName => $list) {
            $role = Role::where('name', $roleName)->where('guard_name', Rbac::GUARD)->first();
            if ($role) {
                $role->givePermissionTo($list);
            }
        }

        foreach (Role::where('guard_name', Rbac::GUARD)->whereNotIn('name', array_keys(self::GRANTS))->get() as $role) {
            $held = $role->permissions->pluck('name')->intersect(array_keys($names))->values()->all();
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

        $names = [];
        foreach (self::GRANTS as $list) {
            foreach ($list as $name) {
                $names[$name] = $name;
            }
        }

        foreach (Role::where('guard_name', Rbac::GUARD)->get() as $role) {
            $held = $role->permissions->pluck('name')->intersect(array_keys($names))->values()->all();
            if ($held !== []) {
                $role->revokePermissionTo($held);
            }
        }

        Permission::whereIn('name', array_keys($names))->delete();

        $registrar->forgetCachedPermissions();
    }
};
