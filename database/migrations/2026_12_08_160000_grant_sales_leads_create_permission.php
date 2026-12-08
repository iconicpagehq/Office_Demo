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

        $permission = Permission::firstOrCreate([
            'name' => 'leads.create',
            'guard_name' => Rbac::GUARD,
        ]);

        $salesRole = Role::where('name', 'sales')
            ->where('guard_name', Rbac::GUARD)
            ->first();

        if ($salesRole && ! $salesRole->hasPermissionTo($permission)) {
            $salesRole->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally non-destructive
    }
};
