<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            if (! Schema::hasIndex('leads', 'leads_email_idx')) {
                $table->index('email', 'leads_email_idx');
            }
            if (! Schema::hasIndex('leads', 'leads_deleted_status_idx')) {
                $table->index(['deleted_at', 'status'], 'leads_deleted_status_idx');
            }
            if (! Schema::hasIndex('leads', 'leads_sheet_deleted_status_idx')) {
                $table->index(['lead_sheet_id', 'deleted_at', 'status'], 'leads_sheet_deleted_status_idx');
            }
            if (! Schema::hasIndex('leads', 'leads_assigned_deleted_status_idx')) {
                $table->index(['assigned_to', 'deleted_at', 'status'], 'leads_assigned_deleted_status_idx');
            }
            if (! Schema::hasIndex('leads', 'leads_created_by_deleted_idx')) {
                $table->index(['created_by', 'deleted_at'], 'leads_created_by_deleted_idx');
            }
            if (! Schema::hasIndex('leads', 'leads_created_at_idx')) {
                $table->index('created_at', 'leads_created_at_idx');
            }
        });

        Schema::table('lead_activities', function (Blueprint $table) {
            if (! Schema::hasIndex('lead_activities', 'lead_activities_lead_created_idx')) {
                $table->index(['lead_id', 'created_at'], 'lead_activities_lead_created_idx');
            }
            if (! Schema::hasIndex('lead_activities', 'lead_activities_user_created_idx')) {
                $table->index(['user_id', 'created_at'], 'lead_activities_user_created_idx');
            }
        });

        Schema::table('lead_followups', function (Blueprint $table) {
            if (! Schema::hasIndex('lead_followups', 'lead_followups_status_date_idx')) {
                $table->index(['status', 'followup_date'], 'lead_followups_status_date_idx');
            }
            if (! Schema::hasIndex('lead_followups', 'lead_followups_lead_status_date_idx')) {
                $table->index(['lead_id', 'status', 'followup_date'], 'lead_followups_lead_status_date_idx');
            }
            if (! Schema::hasIndex('lead_followups', 'lead_followups_user_status_date_idx')) {
                $table->index(['user_id', 'status', 'followup_date'], 'lead_followups_user_status_date_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            foreach ([
                'leads_email_idx',
                'leads_deleted_status_idx',
                'leads_sheet_deleted_status_idx',
                'leads_assigned_deleted_status_idx',
                'leads_created_by_deleted_idx',
                'leads_created_at_idx',
            ] as $idx) {
                if (Schema::hasIndex('leads', $idx)) {
                    $table->dropIndex($idx);
                }
            }
        });

        Schema::table('lead_activities', function (Blueprint $table) {
            foreach (['lead_activities_lead_created_idx', 'lead_activities_user_created_idx'] as $idx) {
                if (Schema::hasIndex('lead_activities', $idx)) {
                    $table->dropIndex($idx);
                }
            }
        });

        Schema::table('lead_followups', function (Blueprint $table) {
            foreach ([
                'lead_followups_status_date_idx',
                'lead_followups_lead_status_date_idx',
                'lead_followups_user_status_date_idx',
            ] as $idx) {
                if (Schema::hasIndex('lead_followups', $idx)) {
                    $table->dropIndex($idx);
                }
            }
        });
    }
};
