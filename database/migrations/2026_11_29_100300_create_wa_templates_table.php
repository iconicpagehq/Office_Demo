<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_templates')) {
            return;
        }

        // Plain saved snippets for the lead-screen modal — deliberately not the
        // HTML marketing-template system. Bulk campaigns (P4) will attach
        // channel=whatsapp to real marketing templates later; these stay the
        // quick "type it twice" shortcut.
        Schema::create('wa_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->text('body');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_templates');
    }
};
