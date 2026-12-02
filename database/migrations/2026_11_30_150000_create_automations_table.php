<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automation definitions: a trigger, an audience and an ordered step list.
 *
 * Steps are JSON rather than a table because they are edited, validated and
 * executed as one unit — a rule whose third step was deleted underneath a live
 * enrollment is a rule that silently mails the wrong thing. The vocabulary is
 * closed (Automation::STEP_TYPES) and validated on write, so nothing here can
 * hold an action the runner does not understand.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('automations')) {
            return;
        }

        Schema::create('automations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->text('description')->nullable();

            // draft | active | paused | archived — only `active` enrolls anyone
            $table->string('status', 20)->default('draft');

            // lead.created | lead.status_changed | followup.completed
            $table->string('trigger', 40);
            $table->json('trigger_config')->nullable();

            $table->json('steps');
            $table->json('audience')->nullable();

            // once_per_lead | every_event | rejoin_after_days
            $table->string('entry_rule', 30)->default('once_per_lead');
            $table->unsignedSmallInteger('rejoin_after_days')->default(0);

            // The send is charged to this user: their data scope decides who is
            // mailable and their daily mailbox cap decides how much goes out.
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->string('paused_reason', 190)->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'trigger']);
            $table->index(['created_by', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automations');
    }
};
