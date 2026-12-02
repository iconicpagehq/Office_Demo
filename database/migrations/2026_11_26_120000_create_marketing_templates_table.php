<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketing_templates')) {
            return;
        }

        Schema::create('marketing_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();

            // Stored raw with {{merge}} tags; the subject is rendered per recipient.
            $table->string('subject');
            $table->longText('html_body');

            // Follow-up templates are picked by event, not by hand: scheduling a
            // meeting sends the row whose followup_event is "meeting_invite".
            $table->string('followup_type')->nullable();
            $table->string('followup_event')->nullable();

            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'followup_event']);
            $table->index(['is_active', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_templates');
    }
};
