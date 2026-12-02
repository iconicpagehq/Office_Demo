<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketing_campaigns') && ! Schema::hasColumn('marketing_campaigns', 'pre_queue_skipped_count')) {
            Schema::table('marketing_campaigns', function (Blueprint $table) {
                $table->unsignedInteger('pre_queue_skipped_count')->default(0)->after('skipped_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('marketing_campaigns') && Schema::hasColumn('marketing_campaigns', 'pre_queue_skipped_count')) {
            Schema::table('marketing_campaigns', function (Blueprint $table) {
                $table->dropColumn('pre_queue_skipped_count');
            });
        }
    }
};
