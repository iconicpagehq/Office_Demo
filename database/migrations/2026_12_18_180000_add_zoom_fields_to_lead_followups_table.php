<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_followups', function (Blueprint $table) {
            if (! Schema::hasColumn('lead_followups', 'zoom_meeting_id')) {
                $table->string('zoom_meeting_id', 60)->nullable()->after('meeting_link');
            }
            if (! Schema::hasColumn('lead_followups', 'zoom_start_url')) {
                $table->text('zoom_start_url')->nullable()->after('zoom_meeting_id');
            }
            if (! Schema::hasColumn('lead_followups', 'zoom_password')) {
                $table->string('zoom_password', 60)->nullable()->after('zoom_start_url');
            }
            if (! Schema::hasColumn('lead_followups', 'meeting_duration')) {
                $table->unsignedSmallInteger('meeting_duration')->default(30)->after('zoom_password');
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_followups', function (Blueprint $table) {
            foreach (['meeting_duration', 'zoom_password', 'zoom_start_url', 'zoom_meeting_id'] as $col) {
                if (Schema::hasColumn('lead_followups', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
