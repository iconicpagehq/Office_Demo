<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_posts', function (Blueprint $table) {
            $table->boolean('client_visible')->default(false)->after('status');
            $table->index(['client_id', 'client_visible', 'status'], 'content_posts_portal_visibility_index');
        });
    }

    public function down(): void
    {
        Schema::table('content_posts', function (Blueprint $table) {
            $table->dropIndex('content_posts_portal_visibility_index');
            $table->dropColumn('client_visible');
        });
    }
};
