<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Follow-ups get a WhatsApp side, not a second follow-up system.
     *
     * `lead_followups` already owns the due date, the owner, the reminder job and
     * every CRM surface that lists them. A WhatsApp follow-up is one of those rows
     * whose channel is WhatsApp and which points at the thread it belongs to — so
     * the follow-up manager, the lead profile and the dashboard all see the same
     * work item instead of two lists that disagree.
     *
     * "due" stays derived from followup_date <= now() while status is pending: a
     * stored flag would go stale the moment nobody runs the scheduler.
     */
    public function up(): void
    {
        if (! Schema::hasTable('lead_followups')) {
            return;
        }

        if (! Schema::hasColumn('lead_followups', 'wa_conversation_id')) {
            Schema::table('lead_followups', function (Blueprint $table) {
                $table->foreignId('wa_conversation_id')->nullable()
                    ->constrained('wa_conversations')
                    ->nullOnDelete();

                // The nudge is one-shot per row; without the marker every tick
                // would re-notify the same overdue follow-up.
                $table->timestamp('wa_reminded_at')->nullable();

                $table->index(['wa_conversation_id'], 'lead_followups_wa_conv');
            });
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE lead_followups MODIFY COLUMN followup_type ENUM('call', 'email', 'meeting', 'visit', 'whatsapp', 'other') NOT NULL DEFAULT 'call'");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('lead_followups') || ! Schema::hasColumn('lead_followups', 'wa_conversation_id')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::table('lead_followups')->where('followup_type', 'whatsapp')->update(['followup_type' => 'other']);
            DB::statement("ALTER TABLE lead_followups MODIFY COLUMN followup_type ENUM('call', 'email', 'meeting', 'visit', 'other') NOT NULL DEFAULT 'call'");
        }

        Schema::table('lead_followups', function (Blueprint $table) {
            $table->dropIndex('lead_followups_wa_conv');
        });

        Schema::table('lead_followups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('wa_conversation_id');
            $table->dropColumn('wa_reminded_at');
        });
    }
};
