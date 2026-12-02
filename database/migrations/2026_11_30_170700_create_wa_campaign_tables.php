<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WhatsApp campaigns get their own two tables rather than a `channel` column
     * on marketing_campaigns.
     *
     * That was the cheaper-sounding option and it is not available:
     * marketing_campaign_recipients.email is NOT NULL and unique per campaign,
     * MarketingCampaignService::evaluate() rejects any lead whose email fails
     * FILTER_VALIDATE_EMAIL, and MarketingDispatcher only renders HTML, decorates it
     * with an open pixel and hands it to EmailLogService. Making email nullable is a
     * table-rebuild ALTER on a live MySQL box and every one of those guards would
     * need a channel branch — one bad merge and the email campaigns that already run
     * in production start skipping recipients.
     *
     * So this reuses the parts that are genuinely shared — the audience filter
     * vocabulary, phone suppression via MarketingSuppression, WaPhone, the queue
     * first send path and the gateway's own min-gap / daily caps — and keeps the
     * email engine byte-for-byte untouched.
     */
    public function up(): void
    {
        if (Schema::hasTable('wa_campaigns')) {
            return;
        }

        Schema::create('wa_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140);
            $table->text('description')->nullable();

            // Frozen at the moment the campaign is scheduled, same rule as the
            // email engine: editing a quick reply afterwards must not silently
            // change what a running campaign is about to send.
            $table->foreignId('wa_template_id')->nullable()->constrained('wa_templates')->nullOnDelete();
            $table->text('body_snapshot')->nullable();
            $table->json('variables_snapshot')->nullable();

            // Optional one attachment for the whole campaign, stored on the
            // private disk like every other WhatsApp file.
            $table->string('media_path', 500)->nullable();
            $table->string('media_name', 180)->nullable();
            $table->string('media_mime', 120)->nullable();
            $table->unsignedInteger('media_size')->nullable();

            // {segment_ids:[], filters:{status,source,assigned_to,...}, lead_ids:[], exclude_phones:[]}
            $table->json('audience')->nullable();

            // draft | scheduled | running | paused | completed | cancelled
            $table->string('status', 14)->default('draft');
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            // Pacing. The gateway already refuses to send faster than
            // WA_MIN_GAP_MS; these two are the campaign's own ceiling, so a
            // thousand-contact list does not become a thousand-message burst the
            // moment the number is otherwise idle.
            $table->unsignedInteger('interval_ms')->default(4000);
            $table->unsignedInteger('max_per_day')->default(100);

            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('paused_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paused_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at'], 'wa_campaign_due');
            $table->index(['created_at'], 'wa_campaign_recent');
        });

        if (! Schema::hasTable('wa_campaign_recipients')) {
            Schema::create('wa_campaign_recipients', function (Blueprint $table) {
                $table->id();
                $table->foreignId('wa_campaign_id')->constrained('wa_campaigns')->cascadeOnDelete();
                $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();

                // Normalised digits, the only address a WhatsApp send has.
                $table->string('phone', 20);
                $table->string('name', 120)->nullable();

                // pending | sending | sent | failed | skipped | cancelled
                $table->string('status', 12)->default('pending');
                // invalid_number | opted_out | duplicate | out_of_scope | no_lead
                $table->string('skip_reason', 30)->nullable();
                $table->string('error', 300)->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);

                $table->foreignId('wa_message_id')->nullable()->constrained('wa_messages')->nullOnDelete();
                $table->timestamp('queued_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                // One message per contact per campaign, enforced by the database
                // rather than by remembering to check.
                $table->unique(['wa_campaign_id', 'phone'], 'wa_campaign_recipient_unique');
                $table->index(['wa_campaign_id', 'status'], 'wa_campaign_recipients_claim');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_campaign_recipients');
        Schema::dropIfExists('wa_campaigns');
    }
};
