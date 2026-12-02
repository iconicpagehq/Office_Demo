<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_campaign_logs')) {
            return;
        }

        // Campaign decisions, not message content: who scheduled it, why it
        // paused, how many were skipped. A campaign that quietly stops is the
        // failure mode a report has to be able to explain afterwards.
        Schema::create('wa_campaign_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wa_campaign_id')->constrained('wa_campaigns')->cascadeOnDelete();
            $table->string('action', 30);
            $table->string('detail', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['wa_campaign_id', 'id'], 'wa_campaign_logs_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_campaign_logs');
    }
};
