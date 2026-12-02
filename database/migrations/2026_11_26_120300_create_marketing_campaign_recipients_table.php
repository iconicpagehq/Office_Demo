<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketing_campaign_recipients')) {
            return;
        }

        // This table is both the work queue and the per-recipient delivery log.
        // Doing it in SQL (claim a row, set next_attempt_at) is what lets a
        // throttled batch send run from a cron tick instead of a long-lived
        // queue worker — which shared Hostinger hosting will not keep alive.
        Schema::create('marketing_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_campaign_id')->constrained('marketing_campaigns')->onDelete('cascade');

            // Denormalised from the campaign: the cooldown guard and the
            // "emailed with template T" segment rule both key on (lead, template)
            // and must not have to join through the campaign to answer.
            $table->foreignId('marketing_template_id')->nullable()->constrained('marketing_templates')->onDelete('set null');

            $table->foreignId('lead_id')->constrained('leads')->onDelete('cascade');

            // One mail per follow-up for bulk follow-up sends; null otherwise.
            $table->foreignId('lead_followup_id')->nullable()->constrained('lead_followups')->onDelete('cascade');

            // Always lowercased. Dedupe and suppression are keyed on this column,
            // and MySQL's default case-insensitive collation is not good enough
            // for an address list that also gets compared in PHP.
            $table->string('email', 255);
            $table->string('name')->nullable();

            // The lead's merge values, frozen when the row is created.
            $table->json('merge_payload')->nullable();

            $table->enum('status', ['pending', 'sending', 'sent', 'failed', 'skipped', 'cancelled'])->default('pending');

            // invalid_email | suppressed | duplicate | cooldown | out_of_scope | daily_cap | bounced
            $table->string('skip_reason')->nullable();

            $table->unsignedTinyInteger('attempts')->default(0);

            // Retry backoff, and the only column the claim query races against.
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('error_message')->nullable();

            $table->string('unsubscribe_token', 64)->nullable();
            $table->string('click_token', 64)->nullable();

            $table->timestamp('sent_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('clicked_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            // Two selected leads sharing one address produce one row, not two mails.
            // Explicit names: MySQL caps identifiers at 64 characters and the
            // auto-generated marketing_campaign_recipients_*_index already runs
            // past that on three-column indexes.
            $table->unique(['marketing_campaign_id', 'email'], 'mcr_campaign_email_unique');
            $table->unique(['unsubscribe_token'], 'mcr_token_unique');

            // The claim query, every minute.
            $table->index(['status', 'next_attempt_at'], 'mcr_due');
            $table->index(['marketing_campaign_id', 'status'], 'mcr_campaign_status');

            // Cooldown guard, per-lead cap, and the lead's Emails tab.
            $table->index(['lead_id', 'marketing_template_id', 'sent_at'], 'mcr_lead_template_sent');
            $table->index(['lead_id', 'sent_at'], 'mcr_lead_sent');

            // Suppression lookup by address, and the hourly mailbox counter.
            $table->index(['email', 'sent_at'], 'mcr_email_sent');
            $table->index('lead_followup_id', 'mcr_followup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_campaign_recipients');
    }
};
