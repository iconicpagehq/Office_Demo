<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('wa_sessions', 'user_id')) {
                $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('wa_sessions', 'session_key')) {
                $table->string('session_key', 64)->default('default')->after('user_id');
            }
        });

        DB::table('wa_sessions')
            ->whereNull('session_key')
            ->orWhere('session_key', '')
            ->update(['session_key' => 'default']);

        Schema::table('wa_sessions', function (Blueprint $table) {
            $table->unique('session_key');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('wa_sessions', function (Blueprint $table) {
            $table->dropUnique(['session_key']);
            $table->dropIndex(['user_id']);
            if (Schema::hasColumn('wa_sessions', 'user_id')) {
                $table->dropConstrainedForeignId('user_id');
            }
            if (Schema::hasColumn('wa_sessions', 'session_key')) {
                $table->dropColumn('session_key');
            }
        });
    }
};
