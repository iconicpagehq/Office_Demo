<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_sessions') && ! Schema::hasColumn('wa_sessions', 'profile_name')) {
            Schema::table('wa_sessions', function (Blueprint $table) {
                // Only what the pairing screen displays. Nothing from
                // auth_info/ — no creds, no device keys, no session ids.
                $table->string('profile_name', 120)->nullable()->after('phone');
                $table->timestamp('last_disconnected_at')->nullable()->after('last_connected_at');
                $table->string('last_error', 300)->nullable()->after('last_disconnected_at');
                $table->timestamp('last_qr_at')->nullable()->after('last_error');
            });
        }

        if (Schema::hasTable('wa_connection_logs')) {
            return;
        }

        // wa_sessions answers "where is it now"; this answers "what happened to
        // it", which is the question asked after the number silently stops
        // replying at 2am. Bounded by a prune in the module's own schedule.
        Schema::create('wa_connection_logs', function (Blueprint $table) {
            $table->id();
            $table->string('state', 20);
            // webhook | action | error — did the gateway tell us, did a person
            // press a button, or did something fail.
            $table->string('source', 12)->default('webhook');
            $table->string('phone', 20)->nullable();
            $table->string('message', 300)->nullable();
            $table->unsignedInteger('reconnect_attempt')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['created_at'], 'wa_conn_logs_recent');
            $table->index(['state', 'created_at'], 'wa_conn_logs_state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_connection_logs');

        if (Schema::hasTable('wa_sessions') && Schema::hasColumn('wa_sessions', 'profile_name')) {
            Schema::table('wa_sessions', function (Blueprint $table) {
                $table->dropColumn(['profile_name', 'last_disconnected_at', 'last_error', 'last_qr_at']);
            });
        }
    }
};
