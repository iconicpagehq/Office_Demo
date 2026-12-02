<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The running state of every automation, as rows rather than as processes.
 *
 * A drip sequence is "a row with a due_at" (D31): cron advances it, a killed
 * PHP process loses nothing, and an enrollment that ran twice because the host
 * overlapped two ticks is a visible bug rather than a second email.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('automation_enrollments')) {
            return;
        }

        Schema::create('automation_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();

            // Identity of the event that opened this enrollment. Part of the
            // unique key below, so `every_event` can run twice for two different
            // status changes while one double-delivered event stays at one row.
            $table->string('entry_key', 90);

            $table->unsignedSmallInteger('step_index')->default(0);

            // pending | completed | stopped | failed
            $table->string('status', 20)->default('pending');

            // When the current step may run: after a `wait`, after quiet hours,
            // or after a retry backoff. Null means due now.
            $table->timestamp('due_at')->nullable();

            $table->string('stop_reason', 40)->nullable();
            $table->json('context')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error', 480)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['automation_id', 'lead_id', 'entry_key'], 'automation_enrollment_entry_unique');
            $table->index(['status', 'due_at'], 'automation_enrollments_due');
            $table->index('lead_id');
        });

        Schema::create('automation_step_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('automation_enrollments')->cascadeOnDelete();

            // Denormalised so a lead timeline and a per-automation report are one
            // indexed query each, without either depending on the other's join.
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->onDelete('set null');

            $table->unsignedSmallInteger('step_index');
            $table->string('action', 40);

            // email | whatsapp | null for steps that touch nothing outside
            $table->string('channel', 12)->nullable();

            // queued | skipped | deferred | failed | done
            $table->string('outcome', 12);

            // Every skip is a decision with words, never silence.
            $table->string('reason', 480)->nullable();

            // email_logs / marketing_campaigns / wa_messages / lead_followups
            $table->string('ref_type', 40)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['lead_id', 'created_at']);
            $table->index(['automation_id', 'outcome']);
            $table->index(['enrollment_id', 'step_index']);
            $table->index(['channel', 'outcome', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_step_logs');
        Schema::dropIfExists('automation_enrollments');
    }
};
