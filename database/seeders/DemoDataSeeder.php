<?php

namespace Database\Seeders;

use App\Models\ExpenseCategory;
use App\Models\LeaveType;
use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * Populates every module with realistic demo records.
 *
 * Safe to re-run: every record is keyed on a stable natural key (email, name,
 * invoice number, project title, user+date) and updated in place.
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->ensureBaseData();

        $this->call([
            DemoUserSeeder::class,
            DemoSalesSeeder::class,
            DemoPortalSeeder::class,
            DemoProjectSeeder::class,
            DemoMarketingSeeder::class,
            DemoFinanceSeeder::class,
            DemoHrSeeder::class,
        ]);

        $this->command?->newLine();
        $this->command?->info('Demo data seeded. Password for every demo account: '.DemoUserSeeder::PASSWORD);
        $this->command?->line('  Managers: rahul.sharma@demo.iconicpages.com, priya.verma@..., arjun.mehta@..., sneha.kapoor@...');
        $this->command?->line('  Staff:    aisha.khan@demo.iconicpages.com and the rest of the demo roster');
        $this->command?->line('  Clients:  meera.portal@novaretail.example, james.portal@apexfitness.example');
    }

    /**
     * DemoDataSeeder can be run on its own with --class, so make sure the
     * vocabulary it depends on exists without re-running the base seeders
     * unnecessarily under DatabaseSeeder.
     */
    protected function ensureBaseData(): void
    {
        if (! User::where('email', 'admin@iconicpages.com')->exists()) {
            $this->call(UserSeeder::class);
        }

        if (! Role::where('name', Rbac::ADMIN_ROLE)->where('guard_name', Rbac::GUARD)->exists()) {
            $this->call(RolePermissionSeeder::class);
        }

        // LOP is the unpaid type payroll deductions are keyed on; an older DB
        // may already have CL/SL/PL but still be missing it.
        if (! LeaveType::where('code', 'LOP')->exists()) {
            $this->call(LeaveTypeSeeder::class);
        }

        if (! ExpenseCategory::where('name', 'Others')->exists()) {
            $this->call(ExpenseCategorySeeder::class);
        }
    }
}