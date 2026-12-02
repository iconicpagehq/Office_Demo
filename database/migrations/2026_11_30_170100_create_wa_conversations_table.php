<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_conversations')) {
            return;
        }

        // One thread per number, and the unit of work for the shared inbox:
        // assignment, status, unread and the composer draft all live here. The
        // messages themselves stay in wa_messages, which keeps working even for
        // rows written before this table existed.
        Schema::create('wa_conversations', function (Blueprint $table) {
            $table->id();

            // 1:1 only, so the normalised number is the natural key. A group JID
            // never reaches this table (the gateway filters them, and so does the
            // processor) — a shared office group is not a sales conversation.
            $table->string('phone', 20)->unique();
            $table->string('jid', 64)->nullable();

            $table->foreignId('contact_id')->nullable()->constrained('wa_contacts')->nullOnDelete();

            // Linked by hand or by phone match. NullOnDelete for both: a thread
            // with a broken link is still a thread, and deleting a lead must not
            // take the message history with it.
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();

            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();

            // open | pending | resolved | closed — plain strings, matching the
            // rest of this module: a nullable MySQL enum is a different set of
            // constraints from a nullable SQLite one, and the model validates.
            $table->string('status', 16)->default('open');
            $table->string('priority', 12)->default('normal');

            // Unread means "since a human last opened this thread", which is not
            // the same as WhatsApp's own read receipts. Counted on write.
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_read_at')->nullable();

            // The chat list must render without joining messages, so the last
            // row is snapshotted rather than fetched per line.
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->string('last_message_body', 300)->nullable();
            $table->string('last_message_direction', 4)->nullable();
            $table->string('last_message_status', 16)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('first_inbound_at')->nullable();
            $table->timestamp('first_outbound_at')->nullable();

            $table->timestamp('pinned_at')->nullable();
            $table->timestamp('muted_at')->nullable();
            $table->timestamp('archived_at')->nullable();

            // Per-thread composer text the salesperson has not sent yet.
            $table->text('draft')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // The inbox's default query: not archived, newest activity first.
            $table->index(['archived_at', 'last_message_at'], 'wa_conv_list');
            $table->index(['assignee_id', 'status'], 'wa_conv_assignee');
            $table->index(['status'], 'wa_conv_status');
            $table->index(['lead_id'], 'wa_conv_lead');
            $table->index(['unread_count'], 'wa_conv_unread');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_conversations');
    }
};
