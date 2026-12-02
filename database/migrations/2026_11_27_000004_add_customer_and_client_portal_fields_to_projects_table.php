<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('client_name')->constrained('customers')->nullOnDelete();
            $table->boolean('client_visible')->default(false)->after('customer_id')->index();
            $table->text('client_update')->nullable()->after('client_visible');
            $table->timestamp('client_updated_at')->nullable()->after('client_update');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->dropIndex(['client_visible']);
            $table->dropColumn(['customer_id', 'client_visible', 'client_update', 'client_updated_at']);
        });
    }
};
