<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketing_suppressions')) {
            return;
        }

        // Keyed by address rather than by lead on purpose: a person who opted out
        // stays opted out even after the lead is deleted, re-imported from the
        // Meta CSV, or entered again under a different name.
        Schema::create('marketing_suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('email', 255)->unique();

            // unsubscribed | bounced | manual | complaint
            $table->string('reason', 30)->default('unsubscribed');

            // Informational: the lead the address came from, if it still exists.
            $table->foreignId('lead_id')->nullable()->constrained('leads')->onDelete('set null');
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('reason');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_suppressions');
    }
};
