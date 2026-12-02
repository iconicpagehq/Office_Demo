<?php

use App\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * WhatsApp permissions.
 *
 * Same explicit-grants-and-revoke shape as the email marketing migration:
 * hidden links are not a restriction. 'whatsapp.pair' goes to no role except
 * admin — pairing a number makes that number the CRM's identity, which is an
 * administration act, not a sales one.
 */
return new class extends Migration
{
    private const GRANTS = [
        'admin' => [
            'whatsapp.view', 'whatsapp.send', 'whatsapp.pair', 'whatsapp.templates',
        ],
        'sales_manager' => [
            'whatsapp.view', 'whatsapp.send', 'whatsapp.templates',
        ],
        'sales' => [
            // view + send: a salesperson messages leads, they do not pair
            // devices or curate the shared snippet list.
            'whatsapp.view', 'whatsapp.send',
        ],
    ];

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $all = [];
        foreach (self::GRANTS as $names) {
            foreach ($names as $name) {
                $all[$name] = $name;
            }
        }

        foreach (array_keys($all) as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => Rbac::GUARD]);
        }

        foreach (self::GRANTS as $roleName => $names) {
            $role = Role::where('name', $roleName)->where('guard_name', Rbac::GUARD)->first();
            if ($role) {
                $role->givePermissionTo($names);
            }
        }

        foreach (Role::where('guard_name', Rbac::GUARD)->whereNotIn('name', array_keys(self::GRANTS))->get() as $role) {
            $held = $role->permissions->pluck('name')->intersect(array_keys($all))->values()->all();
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
