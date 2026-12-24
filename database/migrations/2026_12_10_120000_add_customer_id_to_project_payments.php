<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('project_payments')) {
            return;
        }

        Schema::table('project_payments', function (Blueprint $table) {
            $table->dropForeign(['project_id']);
        });

        Schema::table('project_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('project_id')->nullable()->change();
            $table->foreign('project_id')->references('id')->on('projects')->nullOnDelete();

            if (! Schema::hasColumn('project_payments', 'customer_id')) {
                $table->foreignId('customer_id')
                    ->nullable()
                    ->after('project_id')
                    ->constrained('customers')
                    ->cascadeOnDelete();
                $table->index(['customer_id', 'payment_date']);
            }
        });

        // Backfill customer_id for existing project payments linked to a customer project
        // A correlated subquery, not UPDATE ... JOIN, so SQLite (tests) accepts it too.
        DB::statement('
            UPDATE project_payments
            SET customer_id = (SELECT p.customer_id FROM projects p WHERE p.id = project_payments.project_id)
            WHERE customer_id IS NULL
        ');
    }

    public function down(): void
    {
        if (! Schema::hasTable('project_payments')) {
            return;
        }

        if (Schema::hasColumn('project_payments', 'customer_id')) {
            Schema::table('project_payments', function (Blueprint $table) {
                $table->dropForeign(['customer_id']);
                $table->dropIndex(['customer_id', 'payment_date']);
                $table->dropColumn('customer_id');
            });
        }
    }
};
