<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_sessions')) {
            return;
        }

        // One row, id 1. The gateway holds exactly one WhatsApp session and the
        // webhook keeps overwriting this row's state; a history of states is not
        // needed, wa_message_events already carries the raw trail.
        Schema::create('wa_sessions', function (Blueprint $table) {
            $table->id();
            // connected | pairing | connecting | disconnected | logged_out
            $table->string('state', 20)->default('disconnected');
            $table->string('phone', 20)->nullable();
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_sessions');
    }
};
