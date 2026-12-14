<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

class PruneOldNotifications extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'notifications:prune
                            {--days= : Override retention days (defaults to config notifications.retention_days)}
                            {--dry-run : Show how many notifications would be deleted without deleting them}';

    /**
     * The console command description.
     */
    protected $description = 'Delete notifications older than the configured retention period (default 12 days) from the database';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('notifications.retention_days', 12));
        $days = max(1, $days);
        $cutoff = now()->subDays($days);

        $query = DatabaseNotification::query()->where('created_at', '<', $cutoff);

        if ($this->option('dry-run')) {
            $count = $query->count();
            $this->info("[dry-run] {$count} notification(s) older than {$days} days (before {$cutoff->toDateTimeString()}) would be deleted.");

            return self::SUCCESS;
        }

        $deleted = $query->delete();
        $this->info("Deleted {$deleted} notification(s) older than {$days} days (before {$cutoff->toDateTimeString()}).");

        return self::SUCCESS;
    }
}
