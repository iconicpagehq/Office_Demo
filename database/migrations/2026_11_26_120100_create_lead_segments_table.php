<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lead_segments')) {
            return;
        }

        // A segment is a saved FILTER, never a saved list of lead ids. Membership
        // is re-evaluated on every use, so there is nothing to go stale and no
        // sync job to run.
        Schema::create('lead_segments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('rules');
            $table->boolean('is_shared')->default(false);

            // Display hint only, never used to size an audience.
            $table->unsignedInteger('last_count')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('cascade');
            $table->timestamps();

            $table->unique(['name', 'created_by']);
            $table->index(['is_shared', 'created_by']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_segments');
    }
};
