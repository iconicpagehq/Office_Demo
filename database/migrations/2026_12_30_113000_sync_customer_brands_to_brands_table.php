<?php

use App\Models\Brand;
use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Customer::query()->chunkById(100, function ($customers): void {
            foreach ($customers as $customer) {
                Brand::syncForCustomer($customer);
            }
        });
    }

    public function down(): void
    {
        // Non-destructive backfill; nothing to roll back.
    }
};
