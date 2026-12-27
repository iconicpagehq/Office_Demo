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

        Permission::firstOrCreate(['name' => 'content.share', 'guard_name' => Rbac::GUARD]);

        // Additive only: re-running the role seeder would overwrite live role edits.
        Role::where('guard_name', Rbac::GUARD)
            ->whereIn('name', ['admin', 'marketing_manager', 'marketing'])
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo('content.share'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep permissions on down
    }
};
