<?php

use App\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perm = Permission::where('name', 'invoices.send')->where('guard_name', Rbac::GUARD)->first();
        $role = Role::where('name', 'sales_manager')->where('guard_name', Rbac::GUARD)->first();

        if ($perm && $role && ! $role->hasPermissionTo($perm)) {
            $role->givePermissionTo($perm);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep permission on rollback.
    }
};
