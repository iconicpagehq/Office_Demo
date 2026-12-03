<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('departments') && ! Schema::hasColumn('departments', 'levels')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->json('levels')->nullable()->after('designations');
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'level')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('level', 100)->nullable()->after('designation');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('departments') && Schema::hasColumn('departments', 'levels')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->dropColumn('levels');
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'level')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('level');
            });
        }
    }
};
