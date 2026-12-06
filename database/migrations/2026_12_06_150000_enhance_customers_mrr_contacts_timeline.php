<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                if (! Schema::hasColumn('customers', 'industry')) {
                    $table->string('industry', 120)->nullable()->after('company');
                }
                if (! Schema::hasColumn('customers', 'monthly_mrr')) {
                    $table->decimal('monthly_mrr', 12, 2)->default(0)->after('status');
                }
            });
        }

        if (! Schema::hasTable('customer_contacts')) {
            Schema::create('customer_contacts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->string('name', 150);
                $table->string('email', 190)->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('designation', 120)->nullable();
                $table->boolean('is_primary')->default(false);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['customer_id', 'is_primary']);
            });
        }

        if (! Schema::hasTable('customer_activities')) {
            Schema::create('customer_activities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 60);
                $table->string('title', 180);
                $table->text('description')->nullable();
                $table->timestamps();

                $table->index(['customer_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_activities');
        Schema::dropIfExists('customer_contacts');

        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                $cols = array_filter(['industry', 'monthly_mrr'], fn ($c) => Schema::hasColumn('customers', $c));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
