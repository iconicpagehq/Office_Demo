<?php

namespace App\Console\Commands;

use App\Support\AutomationHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Answers "why did my automation not fire?" without reading logs.
 *
 * On this box the usual answer is infrastructure — cron not installed, worker not
 * running, gateway offline, marketing switched off — and every one of those looks
 * identical from the UI: a rule that is "active" and a lead that never hears
 * anything. This prints the five facts that distinguish them.
 *
 * The numbers come from App\Support\AutomationHealth, which is the same source the
 * JSON endpoint serves, so the terminal and the screen can never disagree.
 */
class AutomationStatus extends Command
{
    protected $signature = 'automation:status';

    protected $description = 'Report whether the automation engine can actually run';

    public function handle(): int
    {
        // Better than an SQL exception on the one command people run to find out
        // why nothing is happening.
        if (! Schema::hasTable('automations')) {
            $this->error('The automation tables do not exist on this database. Run: php artisan migrate');

            return self::FAILURE;
        }

        $snapshot = AutomationHealth::snapshot();
        $flags = $snapshot['flags'];

        $this->table(['Setting', 'Value'], [
            ['AUTOMATION_ENABLED', $this->yesNo($flags['automation_enabled'])],
            ['MARKETING_ENABLED (email steps)', $this->yesNo($flags['email_enabled'])],
            ['WA_ENABLED (WhatsApp steps)', $this->yesNo($flags['whatsapp_enabled'])],
            ['contact cap', $flags['contact_cap'].' per '.$flags['contact_cap_days'].' days (both channels)'],
            ['quiet hours email', $this->quietLabel($snapshot['quiet_hours']['email'])],
            ['quiet hours whatsapp', $this->quietLabel($snapshot['quiet_hours']['whatsapp'])],
            ['batch per tick', (string) $flags['batch_per_run']],
        ]);

        $this->scheduler($snapshot['scheduler']);
        $this->table(['Rules', 'Count'], $this->rows($snapshot['rules']));
        $this->table(['Enrollments', 'Count'], $this->rows($snapshot['enrollments']));
        $this->table(['Step outcomes (24h)', 'Count'], $this->rows($snapshot['outcomes_24h']));
        $this->queueHealth($snapshot['queue']);
        $this->whatsappHealth($snapshot['whatsapp'], $flags['whatsapp_enabled']);

        if ($snapshot['paused_rules'] !== []) {
            $this->table(['Paused rules', 'Reason'], array_map(
                fn (array $row): array => [$row['name'], $row['reason']],
                $snapshot['paused_rules'],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int|string|null>  $counts
     * @return list<array{0: string, 1: string}>
     */
    private function rows(array $counts): array
    {
        return array_map(
            fn (string $key, $value): array => [$key, (string) $value],
            array_keys($counts),
            array_values($counts),
        );
    }

    /**
     * @param  array{last_tick_at: ?string, seconds_since: ?int, firing: bool}  $scheduler
     */
    private function scheduler(array $scheduler): void
    {
        if ($scheduler['last_tick_at'] === null) {
            $this->error('automation:run has never reported a tick. Cron is not calling schedule:run, or AUTOMATION_ENABLED is false.');

            return;
        }

        $minutes = (int) round(((int) $scheduler['seconds_since']) / 60);

        $this->line($scheduler['firing']
            ? "Scheduler: last tick {$minutes}m ago — cron is firing."
            : "Scheduler: last tick {$minutes}m ago — cron has STOPPED firing. Check schedule:run.");
    }

    /**
     * @param  array{readable: bool, depth: array<string, int>, failed_jobs: int, whatsapp_queued: int}  $queue
     */
    private function queueHealth(array $queue): void
    {
        if (! $queue['readable']) {
            $this->warn('Could not read the jobs table (queue not on the database driver?).');
        } else {
            $this->line('Queue depth: '.implode(', ', array_map(
                fn (string $name, int $count): string => $name.'='.$count,
                array_keys($queue['depth']),
                $queue['depth'],
            ))." | failed_jobs={$queue['failed_jobs']}");
        }

        if (array_sum($queue['depth']) > 0) {
            $this->warn('Jobs are waiting. Without a worker nothing leaves the queue: php artisan queue:work --queue=emails,default');
        }

        if ($queue['whatsapp_queued'] > 0) {
            $this->warn("{$queue['whatsapp_queued']} WhatsApp message(s) still queued — same worker, or the gateway is offline.");
        }
    }

    /**
     * @param  array{state: string, phone: ?string, gateway: string}  $whatsapp
     */
    private function whatsappHealth(array $whatsapp, bool $enabled): void
    {
        if (! $enabled) {
            $this->line('WhatsApp: disabled — send_whatsapp steps defer until WA_ENABLED=true.');

            return;
        }

        $this->line(sprintf(
            'WhatsApp: session=%s number=%s gateway=%s',
            $whatsapp['state'],
            $whatsapp['phone'] ?: '-',
            $whatsapp['gateway'],
        ));
    }

    /**
     * @param  array{from: string, to: string, open_now: bool}  $window
     */
    private function quietLabel(array $window): string
    {
        return $window['from'].'–'.$window['to'].' closed ('.(string) config('automation.timezone').')'
            .($window['open_now'] ? ' — open now' : ' — closed now');
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'true' : 'false';
    }
}
