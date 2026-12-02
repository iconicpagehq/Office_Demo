<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * wa_templates becomes the saved-message library the hub needs, instead of a
     * second table beside it. The settings screen already calls these "snippets"
     * and the automation engine already picks a `wa_template_id`, so adding the
     * quick-reply vocabulary here gives the composer shortcuts, the categories
     * and the variables without a parallel CRUD surface.
     */
    public function up(): void
    {
        if (! Schema::hasTable('wa_templates') || Schema::hasColumn('wa_templates', 'shortcut')) {
            return;
        }

        Schema::table('wa_templates', function (Blueprint $table) {
            // sales | support | follow-up | welcome | payment | general
            $table->string('category', 30)->default('general')->after('name');

            // Typed into the composer as /pricing. Null means "a saved snippet
            // with no shortcut", which is what every existing row is.
            $table->string('shortcut', 40)->nullable()->after('category');

            $table->boolean('is_active')->default(true)->after('body');

            // A snippet someone edited is a different artefact from one they
            // wrote, and the difference matters when it is wrong.
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete()->after('created_by');

            $table->index(['shortcut'], 'wa_templates_shortcut');
            $table->index(['category'], 'wa_templates_category');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('wa_templates') || ! Schema::hasColumn('wa_templates', 'shortcut')) {
            return;
        }

        Schema::table('wa_templates', function (Blueprint $table) {
            $table->dropIndex('wa_templates_shortcut');
            $table->dropIndex('wa_templates_category');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn(['category', 'shortcut', 'is_active']);
        });
    }
};
