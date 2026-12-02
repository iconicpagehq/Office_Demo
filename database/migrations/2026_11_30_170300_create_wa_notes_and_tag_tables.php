<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_internal_notes')) {
            return;
        }

        // Team-only. These never leave the CRM, which is exactly why they are
        // not a row in wa_messages: a note in the message table would show up in
        // the thread a customer could be shown, in exports, and in the lead
        // timeline the client portal reads.
        Schema::create('wa_internal_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('wa_conversations')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['conversation_id', 'id'], 'wa_notes_thread');
        });

        if (! Schema::hasTable('wa_chat_tags')) {
            Schema::create('wa_chat_tags', function (Blueprint $table) {
                $table->id();
                $table->string('name', 60)->unique();
                // A free-text colour, not a picker of presets: the inbox uses it
                // as a scanning aid and an invalid value should degrade, not fail.
                $table->string('color', 20)->default('neutral');
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('wa_conversation_tag')) {
            Schema::create('wa_conversation_tag', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained('wa_conversations')->cascadeOnDelete();
                $table->foreignId('tag_id')->constrained('wa_chat_tags')->cascadeOnDelete();
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['conversation_id', 'tag_id'], 'wa_conversation_tag_unique');
                $table->index(['tag_id'], 'wa_conversation_tag_lookup');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_conversation_tag');
        Schema::dropIfExists('wa_chat_tags');
        Schema::dropIfExists('wa_internal_notes');
    }
};
