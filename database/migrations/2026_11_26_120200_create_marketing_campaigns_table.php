<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketing_campaigns')) {
            return;
        }

        Schema::create('marketing_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name');

            // one_click = the lead-screen button, followup = bulk follow-up mail,
            // campaign = the wizard. All three share one pipeline; the kind only
            // decides how the row is grouped in the UI.
            $table->enum('kind', ['campaign', 'one_click', 'followup'])->default('campaign');

            $table->foreignId('marketing_template_id')->nullable()->constrained('marketing_templates')->onDelete('set null');

            // Frozen at first send. Editing a template afterwards cannot change
            // what a running campaign is about to mail.
            $table->json('template_snapshot')->nullable();

            // {segment_ids:[], exclude_segment_ids:[], filters:{}, lead_ids:[], followup_filter:{}}
            $table->json('audience')->nullable();

            $table->enum('status', ['draft', 'scheduled', 'sending', 'sent', 'paused', 'failed'])->default('draft');
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            // Recurring sends (P7). A run creates a child row and advances this
            // pointer, so history stays auditable instead of being overwritten.
            // Plain strings, not enum: a nullable enum is a different constraint
            // on MySQL and SQLite, and these values are validated in the model.
            $table->string('recurrence')->nullable();
            $table->string('recurrence_time', 5)->nullable();
            $table->timestamp('recurrence_next_at')->nullable();
            $table->foreignId('parent_campaign_id')->nullable()->constrained('marketing_campaigns')->onDelete('cascade');

            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('opened_count')->default(0);
            $table->unsignedInteger('clicked_count')->default(0);
            $table->unsignedInteger('unsubscribed_count')->default(0);

            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
            $table->index(['kind', 'created_at']);
            $table->index(['recurrence', 'recurrence_next_at']);

            // The per-sender daily cap (D25) counts today's recipients through the
            // campaign owner, so that join needs to be index-driven.
            $table->index(['created_by', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_campaigns');
    }
};
