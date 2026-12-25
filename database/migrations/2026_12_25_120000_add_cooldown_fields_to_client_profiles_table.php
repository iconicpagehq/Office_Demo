<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_profiles', function (Blueprint $table) {
            $table->timestamp('cooldown_until')->nullable()->after('completed_at');
            $table->timestamp('portal_approved_at')->nullable()->after('cooldown_until');
            $table->unsignedBigInteger('portal_approved_by')->nullable()->after('portal_approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('client_profiles', function (Blueprint $table) {
            $table->dropColumn(['cooldown_until', 'portal_approved_at', 'portal_approved_by']);
        });
    }
};
