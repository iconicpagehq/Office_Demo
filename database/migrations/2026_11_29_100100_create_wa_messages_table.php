<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_messages')) {
            return;
        }

        // The message log: one row per message in either direction. Out rows
        // start as queued and a job drives them to sent; the webhook then
        // promotes sent -> delivered -> read from Baileys receipts keyed by
        // wa_message_id. In rows are written by the webhook.
        Schema::create('wa_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->enum('direction', ['in', 'out'])->default('out');

            // Normalised E.164 digits, the gateway's rules (see WaPhone).
            $table->string('phone', 20);
            $table->string('jid', 64)->nullable();

            $table->text('body');

            $table->string('wa_message_id', 64)->nullable();

            // queued | sent | delivered | read | failed | received
            $table->string('status', 16)->default('queued');
            $table->string('error', 500)->nullable();

            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['wa_message_id'], 'wa_messages_wa_id');
            $table->index(['lead_id', 'created_at'], 'wa_messages_lead');
            $table->index(['phone'], 'wa_messages_phone');
            $table->index(['status', 'created_at'], 'wa_messages_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_messages');
    }
};
