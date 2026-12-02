<?php

use App\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Email marketing permissions.
 *
 * The audience is narrower than the rest of this app (admin + the sales team
 * only), so this migration does two things a normal grant loop forgets: it
 * names the roles that get access explicitly, and it revokes from every other
 * role so re-running it cannot leave a stale grant behind. Without the revoke,
 * a permission handed to a marketing user during an experiment would survive
 * forever and the "admin + sales only" rule would silently rot.
 */
return new class extends Migration
{
    /** Roles that may use lead email, and what each of them gets. */
    private const GRANTS = [
        'admin' => [
            'email_marketing.view', 'email_marketing.create', 'email_marketing.edit',
            'email_marketing.delete', 'email_marketing.send', 'email_marketing.templates',
            'email_marketing.suppressions.manage', 'email_marketing.export', 'email_marketing.reports',
            'lead_segments.view', 'lead_segments.create', 'lead_segments.edit',
            'lead_segments.delete', 'lead_segments.share',
            'followup_email.send',
        ],
        'sales_manager' => [
            // No export: a recipient list is a customer-data export and that
            // capability already sits on leads.export for admins only here.
            'email_marketing.view', 'email_marketing.create', 'email_marketing.edit',
            'email_marketing.send', 'email_marketing.templates',
            'email_marketing.suppressions.manage', 'email_marketing.reports',
            'lead_segments.view', 'lead_segments.create', 'lead_segments.edit',
            'lead_segments.delete', 'lead_segments.share',
            'followup_email.send',
        ],
        'sales' => [
            // view + send only. A salesperson picks a template, they do not
            // invent one, and they do not manage the suppression list.
            'email_marketing.view', 'email_marketing.send',
            'lead_segments.view', 'lead_segments.create', 'lead_segments.edit',
            'followup_email.send',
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

        // Revoke from every role that is not in GRANTS, including roles created
        // later. A hidden link is not a restriction; this is the grant half of it.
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
