<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wa_messages') || Schema::hasColumn('wa_messages', 'media_path')) {
            return;
        }

        // The bytes never live in the row: Laravel stores the file on the
        // private disk and this is the pointer plus what WhatsApp was told.
        Schema::table('wa_messages', function (Blueprint $table) {
            $table->string('media_path', 500)->nullable()->after('body');
            $table->string('media_name', 180)->nullable()->after('media_path');
            $table->string('media_mime', 120)->nullable()->after('media_name');
            $table->unsignedInteger('media_size')->nullable()->after('media_mime');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('wa_messages')) {
            return;
        }

        Schema::table('wa_messages', function (Blueprint $table) {
            foreach (['media_path', 'media_name', 'media_mime', 'media_size'] as $column) {
                if (Schema::hasColumn('wa_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
