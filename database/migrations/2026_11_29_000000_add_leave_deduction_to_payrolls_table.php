<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->decimal('unpaid_leave_days', 4, 1)->default(0)->after('other_deductions');
            $table->decimal('leave_deduction', 12, 2)->default(0)->after('unpaid_leave_days');
        });
    }

    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropColumn(['unpaid_leave_days', 'leave_deduction']);
        });
    }
};