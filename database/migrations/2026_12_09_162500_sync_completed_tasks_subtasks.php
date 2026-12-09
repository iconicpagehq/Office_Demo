<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Backfill any already-completed tasks whose subtasks remained unchecked before the sync fix
        $completedTaskIds = DB::table('tasks')
            ->where('status', 'completed')
            ->pluck('id');

        if ($completedTaskIds->isNotEmpty()) {
            DB::table('task_subtasks')
                ->whereIn('task_id', $completedTaskIds)
                ->where('is_completed', false)
                ->update([
                    'is_completed' => true,
                    'updated_at' => now(),
                ]);

            DB::table('tasks')
                ->whereIn('id', $completedTaskIds)
                ->where('progress', '!=', 100)
                ->update([
                    'progress' => 100,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Non-destructive backfill
    }
};
