<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_posts', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable()->after('status');
        });

        // Posts already past approval stay publishable.
        DB::table('content_posts')
            ->whereIn('status', ['approved', 'scheduled', 'published', 'failed'])
            ->update(['approved_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('content_posts', function (Blueprint $table) {
            $table->dropColumn('approved_at');
        });
    }
};
