<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketing_campaigns')) {
            Schema::table('marketing_campaigns', function (Blueprint $table) {
                if (! Schema::hasColumn('marketing_campaigns', 'open_tracking')) {
                    $table->boolean('open_tracking')->default(false)->after('notes');
                }

                if (! Schema::hasColumn('marketing_campaigns', 'click_tracking')) {
                    $table->boolean('click_tracking')->default(false)->after('open_tracking');
                }
            });
        }

        if (Schema::hasTable('marketing_campaign_recipients')) {
            Schema::table('marketing_campaign_recipients', function (Blueprint $table) {
                if (! Schema::hasColumn('marketing_campaign_recipients', 'tracking_links')) {
                    $table->json('tracking_links')->nullable()->after('click_token');
                }

                $table->unique('click_token', 'mcr_click_token_unique');
                $table->index('opened_at', 'mcr_opened');
                $table->index('clicked_at', 'mcr_clicked');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('marketing_campaign_recipients')) {
            Schema::table('marketing_campaign_recipients', function (Blueprint $table) {
                $table->dropIndex('mcr_click_token_unique');
                $table->dropIndex('mcr_opened');
                $table->dropIndex('mcr_clicked');
                $table->dropColumn('tracking_links');
            });
        }

        if (Schema::hasTable('marketing_campaigns')) {
            Schema::table('marketing_campaigns', function (Blueprint $table) {
                $table->dropColumn(['open_tracking', 'click_tracking']);
            });
        }
    }
};
