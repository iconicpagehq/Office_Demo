<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Schedule recurring invoice generation daily at 6:00 AM IST
Schedule::command('invoices:generate-recurring')
    ->dailyAt('06:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(5) // Lock expires after 5 minutes
    ->runInBackground()
    ->onSuccess(function () {
        \Illuminate\Support\Facades\Log::info('✅ Recurring invoices generated successfully', [
            'timestamp' => now(),
            'schedule' => 'daily_6am'
        ]);
    })
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('❌ Recurring invoice generation failed', [
            'timestamp' => now(),
            'schedule' => 'daily_6am',
            'action_required' => 'Check logs and run manually: php artisan invoices:generate-recurring'
        ]);
        // TODO: Send email notification to admin
    });

// Follow-up reminders: notify 30/15/10/5 minutes before each pending follow-up
Schedule::call(function () {
    app(\App\Services\FollowupReminderService::class)->dispatchDueReminders();
})->everyMinute()->name('followup-reminders')->withoutOverlapping();

// Schedule overdue invoice reminders daily at 9:00 AM IST
Schedule::command('invoices:send-overdue-reminders')
    ->dailyAt('09:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(15)
    ->runInBackground()
    ->onSuccess(function () {
        \Illuminate\Support\Facades\Log::info('✅ Overdue invoice reminders sent successfully', [
            'timestamp' => now(),
            'schedule' => 'daily_9am'
        ]);
    })
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('❌ Overdue invoice reminders failed', [
            'timestamp' => now(),
            'schedule' => 'daily_9am',
            'action_required' => 'Check logs and run manually: php artisan invoices:send-overdue-reminders'
        ]);
    });

// Schedule auto punch-out for unclosed shifts daily at 23:50 IST
Schedule::command('attendance:auto-punch-out')
    ->dailyAt('23:50')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onSuccess(function () {
        \Illuminate\Support\Facades\Log::info('✅ Unclosed employee shifts auto-clocked out', [
            'timestamp' => now(),
            'schedule' => 'daily_2350'
        ]);
    })
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('❌ Attendance auto punch-out job failed', [
            'timestamp' => now(),
            'schedule' => 'daily_2350'
        ]);
    });

// Schedule auto-marking absents for unpunched employees daily at 23:59 IST
Schedule::command('attendance:mark-absents')
    ->dailyAt('23:59')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onSuccess(function () {
        \Illuminate\Support\Facades\Log::info('✅ Unpunched employee attendance auto-marked as absent/holiday', [
            'timestamp' => now(),
            'schedule' => 'daily_2359'
        ]);
    })
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('❌ Attendance auto-absent job failed', [
            'timestamp' => now(),
            'schedule' => 'daily_2359'
        ]);
    });

// Schedule task deadline checks and missed task threshold notifications
Schedule::command('tasks:check-overdue')
    ->hourly()
    ->between('09:00', '20:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->runInBackground();

// Schedule check for missed social media content publishing schedules
Schedule::command('content:check-missed-schedules')
    ->everyFifteenMinutes()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->runInBackground();

// Lead email: the recipient table is the queue and this tick is the worker.
// Cron is the only transport that survives shared Hostinger hosting, so the
// schedule is per-minute (throttled inside the command by the mailbox budget)
// rather than one long-running send. The command no-ops when MARKETING_ENABLED
// is false, which is why it is registered unconditionally.
Schedule::command('marketing:send')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::warning('marketing:send tick failed', [
            'action_required' => 'Check the SMTP credentials, then run: php artisan marketing:send --limit=1',
        ]);
    });

// Recurring campaigns: this tick only creates the run's campaign row and moves
// the cadence's pointer; marketing:send above mails it under the mailbox budget.
// Every minute because recurrence_time is a wall-clock time a manager picks,
// not a schedule this file knows about.
Schedule::command('marketing:run-recurring')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::warning('marketing:run-recurring tick failed', [
            'action_required' => 'Run: php artisan marketing:run-recurring --dry-run, then check the cadence rows on the campaigns screen.',
        ]);
    });

// Automations: same shape as marketing:send — a row with a due_at, advanced by
// cron, one step at a time. Registered unconditionally because the command no-ops
// on AUTOMATION_ENABLED, so switching the engine off is one env line and never a
// missing schedule entry that silently stops a rule months later.
Schedule::command('automation:run')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::warning('automation:run tick failed', [
            'action_required' => 'Run: php artisan automation:run --dry-run, then php artisan automation:status.',
        ]);
    });

// WhatsApp campaigns: same shape as marketing:send — the recipient table is the
// queue, this tick is the worker, and the batch is bounded inside the command by
// the campaign's own daily cap. Registered unconditionally because the command
// no-ops when the gateway is offline, so switching WhatsApp off is one env line
// rather than a schedule someone has to remember to remove.
Schedule::command('wa:campaigns:tick')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::warning('wa:campaigns:tick failed', [
            'action_required' => 'Run: php artisan wa:campaigns:tick --dry-run, then check the pairing on /whatsapp/settings.',
        ]);
    });

// The due-soon nudge for WhatsApp follow-ups. Every five minutes rather than every
// one: this is a reminder for a human, not a transport, and the marker on the row
// means one follow-up can only ever nag once.
Schedule::command('wa:followups:tick')
    ->everyFiveMinutes()
    ->between('09:00', '20:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(4)
    ->runInBackground();

// Gamification has no task-event hook: this sweep is what turns completed work and
// designations into frame and badge unlocks, so a schedule gap means silent
// starvation rather than an error. Hourly keeps an employee's promotion visible
// within the same working day.
Schedule::command('gamification:evaluate-frames')
    ->hourlyAt(12)
    ->withoutOverlapping(20)
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::warning('gamification:evaluate-frames failed', [
            'action_required' => 'Run: php artisan gamification:evaluate-frames --dry-run, then gamification:reconcile-unlocks.',
        ]);
    });

// An evaluation that threw is parked as a failed frame_unlock_events row instead of
// being lost. This retries them; running it twice changes nothing because the
// evaluation key already exists for anything that succeeded.
Schedule::command('gamification:reconcile-unlocks')
    ->hourlyAt(42)
    ->withoutOverlapping(15)
    ->runInBackground();

// Expired champion overlays already stop rendering (the unlock query filters
// expires_at); this only clears a stale equipment pointer and the cached identity
// behind it. Early and daily — nobody should open the arena to a crown they
// lost last night.
Schedule::command('gamification:expire-effects')
    ->dailyAt('02:10')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->runInBackground();

// Auto-delete notifications older than 12 days from the database daily.
Schedule::command('notifications:prune')
    ->dailyAt('02:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onSuccess(function () {
        \Illuminate\Support\Facades\Log::info('Pruned old notifications (>12 days)', [
            'timestamp' => now(),
            'schedule' => 'daily_0230',
        ]);
    })
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('Failed to prune old notifications', [
            'timestamp' => now(),
            'schedule' => 'daily_0230',
            'action_required' => 'Run manually: php artisan notifications:prune',
        ]);
    });



