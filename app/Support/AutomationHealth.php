<?php

namespace App\Support;

use App\Models\Automation;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepLog;
use App\Models\WaMessage;
use App\Models\WaSession;
use App\Services\WhatsappGatewayService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The engine's own read-out, in one place.
 *
 * `automation:status` and `GET /api/health/automation` both show this, because the
 * question — "why did my sequence not fire?" — has the same answer from a terminal
 * and from a browser, and two implementations of it would drift the first time a
 * check was added to one of them.
 *
 * Every value is a fact about infrastructure, never about a lead: a person who can
 * read health is not thereby entitled to read who is inside a sequence.
 */
final class AutomationHealth
{
    /** Seconds after which a missing tick means cron stopped, not "nothing was due". */
    public const STALE_AFTER_SECONDS = 300;

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        return [
            'flags' => [
                'automation_enabled' => (bool) config('automation.enabled', false),
                'email_enabled' => (bool) config('marketing.enabled', false),
                'whatsapp_enabled' => (bool) config('whatsapp.enabled', false),
                'contact_cap' => (int) config('automation.contact_cap', 0),
                'contact_cap_days' => (int) config('automation.contact_cap_days', 7),
                'batch_per_run' => (int) config('automation.batch_per_run', 20),
            ],
            'quiet_hours' => [
                'email' => self::window('email'),
                'whatsapp' => self::window('whatsapp'),
            ],
            'scheduler' => self::scheduler(),
            'rules' => self::byStatus(Automation::query(), [
                Automation::STATUS_ACTIVE,
                Automation::STATUS_DRAFT,
                Automation::STATUS_PAUSED,
                Automation::STATUS_ARCHIVED,
            ]),
            'enrollments' => self::enrollments(),
            'outcomes_24h' => self::outcomes(),
            'queue' => self::queue(),
            'whatsapp' => self::whatsapp(),
            'paused_rules' => Automation::query()
                ->where('status', Automation::STATUS_PAUSED)
                ->whereNotNull('paused_reason')
                ->get(['name', 'paused_reason'])
                ->map(fn (Automation $a): array => ['name' => $a->name, 'reason' => (string) $a->paused_reason])
                ->all(),
        ];
    }

    /**
     * `due_now` is the number an operator cares about; the rest say why it is stuck.
     *
     * @return array<string, int>
     */
    private static function enrollments(): array
    {
        return [
            'due_now' => AutomationEnrollment::query()->due()->count(),
        ] + self::byStatus(AutomationEnrollment::query(), [
            AutomationEnrollment::STATUS_PENDING,
            AutomationEnrollment::STATUS_RUNNING,
            AutomationEnrollment::STATUS_COMPLETED,
            AutomationEnrollment::STATUS_STOPPED,
            AutomationEnrollment::STATUS_FAILED,
        ]);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  list<string>  $statuses
     * @return array<string, int>
     */
    private static function byStatus(\Illuminate\Database\Eloquent\Builder $query, array $statuses): array
    {
        $counts = $query->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        $out = [];

        foreach ($statuses as $status) {
            $out[$status] = (int) ($counts[$status] ?? 0);
        }

        return $out;
    }

    /**
     * @return array{from: string, to: string, open_now: bool}
     */
    private static function window(string $channel): array
    {
        return [
            'from' => (string) config("automation.quiet_hours.{$channel}.from"),
            'to' => (string) config("automation.quiet_hours.{$channel}.to"),
            'open_now' => AutomationWindow::isOpen($channel),
        ];
    }

    /**
     * @return array{last_tick_at: ?string, seconds_since: ?int, firing: bool}
     */
    private static function scheduler(): array
    {
        $lastTick = Cache::get('automation:last_tick');

        if ($lastTick === null) {
            return ['last_tick_at' => null, 'seconds_since' => null, 'firing' => false];
        }

        $secondsSince = time() - (int) $lastTick;

        return [
            'last_tick_at' => \Illuminate\Support\Carbon::createFromTimestamp((int) $lastTick)->toIso8601String(),
            'seconds_since' => $secondsSince,
            'firing' => $secondsSince <= self::STALE_AFTER_SECONDS,
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function outcomes(): array
    {
        $since = AutomationWindow::now()->subDay();

        $out = [];

        foreach (AutomationStepLog::OUTCOMES as $outcome) {
            $out[$outcome] = AutomationStepLog::query()
                ->where('outcome', $outcome)
                ->where('created_at', '>=', $since)
                ->count();
        }

        return $out;
    }

    /**
     * A queue that is not draining is the signature of no worker, and it is the
     * difference between "the message will go out" and "the message will never go
     * out". WhatsApp steps are the only part of the engine that needs one.
     *
     * @return array{readable: bool, depth: array<string, int>, failed_jobs: int, whatsapp_queued: int}
     */
    private static function queue(): array
    {
        $waQueued = WaMessage::query()->where('status', WaMessage::STATUS_QUEUED)->count();

        try {
            $depth = DB::table('jobs')
                ->selectRaw('queue, count(*) as aggregate')
                ->groupBy('queue')
                ->pluck('aggregate', 'queue')
                ->map(fn ($count): int => (int) $count)
                ->all();

            return [
                'readable' => true,
                'depth' => $depth === [] ? ['(empty)' => 0] : $depth,
                'failed_jobs' => DB::table('failed_jobs')->count(),
                'whatsapp_queued' => $waQueued,
            ];
        } catch (Throwable) {
            // sync/array queue driver, or the tables were never migrated. Either way
            // the answer is "there is nothing to read here", not "the queue is empty".
            return ['readable' => false, 'depth' => [], 'failed_jobs' => 0, 'whatsapp_queued' => $waQueued];
        }
    }

    /**
     * @return array{state: string, phone: ?string, gateway: string}
     */
    private static function whatsapp(): array
    {
        if (! (bool) config('whatsapp.enabled', false)) {
            return ['state' => 'disabled', 'phone' => null, 'gateway' => 'disabled'];
        }

        $session = WaSession::singleton();

        try {
            app(WhatsappGatewayService::class)->status();
            $gateway = 'reachable';
        } catch (Throwable $e) {
            $gateway = 'unreachable: '.substr($e->getMessage(), 0, 60);
        }

        return [
            'state' => (string) $session->state,
            'phone' => $session->phone ? (string) $session->phone : null,
            'gateway' => $gateway,
        ];
    }
}
