<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_message_events')) {
            return;
        }

        // Raw webhook payloads, kept so an event that a handler mishandled can
        // still be replayed by hand. Trimmed and short-lived by design — this
        // table is a troubleshooting aid, not the message log.
        Schema::create('wa_message_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 64);
            $table->json('payload');
            $table->timestamps();

            $table->index(['event', 'created_at'], 'wa_events_kind');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_message_events');
    }
};
