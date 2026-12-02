<?php

use App\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permissions for the WhatsApp Sales Hub surfaces.
 *
 * 'assign' is separate from 'send' because moving a conversation to another
 * person's name is a supervisory act: it changes who a customer is talking to.
 * 'manage' covers the things that repeat themselves at scale — campaigns, the
 * shared tag vocabulary and removing a thread — which is the same reasoning that
 * keeps 'pair' admin-only.
 *
 * RolePermissionSeeder owns these grants too (it syncs role lists, so a
 * permission missing there is revoked on the next re-seed); this migration exists
 * so an already-deployed database gets them without a full re-seed.
 */
return new class extends Migration
{
    private const GRANTS = [
        'admin' => [
            'whatsapp.view', 'whatsapp.send', 'whatsapp.pair', 'whatsapp.templates',
            'whatsapp.assign', 'whatsapp.manage',
        ],
        'sales_manager' => [
            'whatsapp.view', 'whatsapp.send', 'whatsapp.templates',
            'whatsapp.assign', 'whatsapp.manage',
        ],
        'sales' => [
            // A rep works the inbox and may hand a chat to a colleague; they do
            // not pair devices, curate the shared library or run campaigns.
            'whatsapp.view', 'whatsapp.send', 'whatsapp.assign',
        ],
    ];

    private const HUB = ['whatsapp.assign', 'whatsapp.manage'];

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (self::HUB as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => Rbac::GUARD]);
        }

        foreach (self::GRANTS as $roleName => $names) {
            $role = Role::where('name', $roleName)->where('guard_name', Rbac::GUARD)->first();

            if ($role) {
                $role->givePermissionTo(array_intersect($names, self::HUB));
            }
        }

        // Every other role loses the hub, so a ticketing or HR account cannot
        // message customers from the office number.
        foreach (Role::where('guard_name', Rbac::GUARD)->whereNotIn('name', array_keys(self::GRANTS))->get() as $role) {
            $held = $role->permissions->pluck('name')->intersect(self::HUB)->values()->all();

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

        foreach (Role::where('guard_name', Rbac::GUARD)->get() as $role) {
            $held = $role->permissions->pluck('name')->intersect(self::HUB)->values()->all();

            if ($held !== []) {
                $role->revokePermissionTo($held);
            }
        }

        Permission::whereIn('name', self::HUB)->delete();

        $registrar->forgetCachedPermissions();
    }
};
