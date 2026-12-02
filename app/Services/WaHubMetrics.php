<?php

namespace App\Services;

use App\Models\LeadFollowup;
use App\Models\User;
use App\Models\WaCampaign;
use App\Models\WaCampaignRecipient;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Models\WaMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Every number on the WhatsApp dashboard, read from the rows that exist.
 *
 * The rule this class exists to enforce: a figure either comes from a query or it
 * does not appear. There is no "estimated", no rounded-up placeholder and no
 * carried-over total, because a manager who sees 47 replies will act on 47.
 *
 * Each metric also returns the condition it was counted under (`basis`), so the
 * screen can state it next to the number. "Average first reply 12 min" is a claim;
 * "across the 31 chats in this window where the office answered at all" is a
 * measurement.
 */
class WaHubMetrics
{
    /**
     * @return array<string, mixed>
     */
    public function for(?User $user, int $rangeDays, ?int $employeeId = null, ?string $status = null): array
    {
        // "Last 7 days" ends today, so the window starts 6 days back. Starting 7
        // days back would drop the current day out of the trend series, and a
        // dashboard whose right-hand edge is yesterday is read as "today was quiet".
        $since = now()->subDays(max(1, $rangeDays) - 1)->startOfDay();

        $threads = $this->threads($user, $employeeId, $status, $since);

        return [
            'range_days' => $rangeDays,
            'since' => $since->toIso8601String(),
            'threads' => $this->threadsBlock($threads),
            'contacts' => $this->contactsBlock($user, $since),
            'messages' => $this->messagesBlock($user, $since, $employeeId),
            'responsiveness' => $this->responsivenessBlock($threads),
            'queue' => $this->queueBlock($user, $employeeId),
            'followups' => $this->followupsBlock($user, $since),
            'campaigns' => $this->campaignsBlock($user, $since),
            'employees' => $this->employeesBlock($user, $since, $rangeDays),
            'trend' => $this->trendBlock($user, $since, $rangeDays),
        ];
    }

    /**
     * The chat list this window, this owner and this status can reach.
     *
     * One closure reused by every thread-shaped metric, so "unread", "unanswered"
     * and "handled by Priya" are all counting the same set of rows.
     *
     * @return callable(): Builder<WaConversation>
     */
    private function threads(?User $user, ?int $employeeId, ?string $status, Carbon $since): callable
    {
        return function () use ($user, $employeeId, $status, $since): Builder {
            $query = WaConversation::query()
                ->visibleTo($user)
                ->where(function (Builder $w) use ($since): void {
                    $w->where('last_message_at', '>=', $since)->orWhereNull('last_message_at');
                });

            if ($employeeId !== null) {
                $query->where('assignee_id', $employeeId);
            }

            if (in_array((string) $status, WaConversation::STATUSES, true)) {
                $query->where('status', $status);
            }

            return $query;
        };
    }

    /**
     * @param  callable(): Builder<WaConversation>  $threads
     * @return array<string, mixed>
     */
    private function threadsBlock(callable $threads): array
    {
        $all = $threads();

        return [
            'total' => (clone $all)->count(),
            'open' => (clone $all)->where('status', WaConversation::STATUS_OPEN)->count(),
            'pending' => (clone $all)->where('status', WaConversation::STATUS_PENDING)->count(),
            'resolved' => (clone $all)->where('status', WaConversation::STATUS_RESOLVED)->count(),
            'closed' => (clone $all)->where('status', WaConversation::STATUS_CLOSED)->count(),
            'unassigned' => (clone $all)->whereNull('assignee_id')->whereIn('status', [WaConversation::STATUS_OPEN, WaConversation::STATUS_PENDING])->count(),
            'unread' => (clone $all)->where('unread_count', '>', 0)->count(),
            'archived' => (clone $all)->whereNotNull('archived_at')->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contactsBlock(?User $user, Carbon $since): array
    {
        // New = first seen in the window. A contact who merely wrote again is not
        // new, and counting them would make the number move when nothing changed.
        $new = WaContact::query()->where('first_seen_at', '>=', $since);
        $optedOut = WaContact::query()->whereNotNull('opted_out_at');

        if (! $user?->can('whatsapp.manage')) {
            $visible = WaConversation::query()->visibleTo($user)->select('contact_id');
            $new->whereIn('id', $visible);
            $optedOut->whereIn('id', $visible);
        }

        return [
            'total' => WaContact::query()->count(),
            'new' => (clone $new)->count(),
            'linked_to_lead' => WaContact::query()->whereNotNull('lead_id')->count(),
            'linked_to_customer' => WaContact::query()->whereNotNull('customer_id')->count(),
            'unlinked' => WaContact::query()->whereNull('lead_id')->whereNull('customer_id')->count(),
            'opted_out' => (clone $optedOut)->count(),
            'basis' => 'wa_contacts rows, first_seen_at inside the window',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function messagesBlock(?User $user, Carbon $since, ?int $employeeId): array
    {
        $base = fn (): Builder => $this->messages($user, $since, $employeeId);

        $byStatus = (clone $base())
            ->selectRaw('direction, status, count(*) as c')
            ->groupBy('direction', 'status')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->direction.'.'.$row->status => (int) $row->c]);

        return [
            'inbound' => (int) $byStatus->filter(fn ($v, $k) => str_starts_with($k, 'in.'))->sum(),
            'outbound' => (int) $byStatus->filter(fn ($v, $k) => str_starts_with($k, 'out.'))->sum(),
            'queued' => (int) ($byStatus['out.'.WaMessage::STATUS_QUEUED] ?? 0),
            'sent' => (int) ($byStatus['out.'.WaMessage::STATUS_SENT] ?? 0),
            'delivered' => (int) ($byStatus['out.'.WaMessage::STATUS_DELIVERED] ?? 0),
            'read' => (int) ($byStatus['out.'.WaMessage::STATUS_READ] ?? 0),
            'failed' => (int) ($byStatus['out.'.WaMessage::STATUS_FAILED] ?? 0),
            'with_media' => (clone $base())->where('direction', WaMessage::DIRECTION_OUT)
                ->where('message_type', '!=', WaMessage::TYPE_TEXT)->count(),
            'basis' => 'wa_messages rows inside the window; delivered and read only move on a Baileys receipt',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function responsivenessBlock(callable $threads): array
    {
        $all = $threads();

        // Only chats where both halves happened count. A thread the customer never
        // started, or the office never answered, has no first reply to average.
        $pairs = (clone $all)
            ->whereNotNull('first_inbound_at')
            ->whereNotNull('first_outbound_at')
            ->whereColumn('first_outbound_at', '>=', 'first_inbound_at')
            ->get(['first_inbound_at', 'first_outbound_at']);

        $minutes = $pairs->map(
            fn (WaConversation $c) => $c->first_inbound_at->diffInMinutes($c->first_outbound_at, false)
        )->filter(fn ($m) => $m >= 0);

        $answered = (clone $all)->whereNotNull('first_outbound_at')->count();
        $total = (clone $all)->whereNotNull('first_inbound_at')->count();

        // The customer wrote, and nothing has come back since. This is the number
        // that should make a manager get up.
        $waiting = (clone $all)
            ->where('last_message_direction', WaMessage::DIRECTION_IN)
            ->whereIn('status', [WaConversation::STATUS_OPEN, WaConversation::STATUS_PENDING])
            ->count();

        return [
            'chats_answered' => $answered,
            'chats_started' => $total,
            'answer_rate' => $total > 0 ? (int) round(($answered / $total) * 100) : null,
            'avg_first_reply_minutes' => $minutes->isEmpty() ? null : (int) round($minutes->avg()),
            'median_first_reply_minutes' => $minutes->isEmpty() ? null : (int) round($minutes->median()),
            'fastest_reply_minutes' => $minutes->isEmpty() ? null : (int) floor($minutes->min()),
            'waiting_for_us' => $waiting,
            'basis' => 'first_outbound_at minus first_inbound_at on '.$pairs->count().' chat(s) where the office replied',
        ];
    }

    /**
     * What a person walking in should do first.
     *
     * @return array<string, mixed>
     */
    private function queueBlock(?User $user, ?int $employeeId): array
    {
        $since = now()->subDay();

        $query = WaConversation::query()
            ->visibleTo($user)
            ->whereIn('status', [WaConversation::STATUS_OPEN, WaConversation::STATUS_PENDING])
            ->where('last_message_direction', WaMessage::DIRECTION_IN)
            ->when($employeeId !== null, fn (Builder $q) => $q->where('assignee_id', $employeeId));

        $stale = (clone $query)->where('last_message_at', '<', $since)->count();

        return [
            'needs_reply' => (clone $query)->count(),
            'quiet_over_24h' => $stale,
            'oldest_waiting_at' => optional((clone $query)->orderBy('last_message_at')->value('last_message_at'))->toIso8601String(),
            'basis' => 'open or pending chats whose newest message came from the customer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function followupsBlock(?User $user, Carbon $since): array
    {
        $base = fn (): Builder => LeadFollowup::query()
            ->where('status', 'pending')
            ->applyDataScope($user, 'followups');

        return [
            'overdue' => (clone $base())->where('followup_date', '<', now())->count(),
            'today' => (clone $base())->whereDate('followup_date', now()->toDateString())->count(),
            'due_in_7_days' => (clone $base())
                ->where('followup_date', '>', now())
                ->where('followup_date', '<=', now()->addDays(7))->count(),
            'whatsapp_channel' => (clone $base())->where('followup_type', 'whatsapp')->count(),
            'made_since_window_start' => LeadFollowup::query()
                ->applyDataScope($user, 'followups')
                ->where('followup_type', 'whatsapp')
                ->where('created_at', '>=', $since)
                ->count(),
            'basis' => 'pending lead_followups rows on leads and chats you can see',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function campaignsBlock(?User $user, Carbon $since): array
    {
        $query = WaCampaign::query()->where('created_at', '>=', $since);

        if (! $user?->can('whatsapp.manage')) {
            $query->where('created_by', $user?->id);
        }

        $ids = (clone $query)->pluck('id');

        $byStatus = $ids->isEmpty()
            ? collect()
            : WaCampaignRecipient::query()->whereIn('wa_campaign_id', $ids)
                ->selectRaw('status, count(*) as c')
                ->groupBy('status')
                ->pluck('c', 'status');

        return [
            'campaigns' => (clone $query)->count(),
            'running' => (clone $query)->where('status', WaCampaign::STATUS_RUNNING)->count(),
            'scheduled' => (clone $query)->where('status', WaCampaign::STATUS_SCHEDULED)->count(),
            'paused' => (clone $query)->where('status', WaCampaign::STATUS_PAUSED)->count(),
            'sent' => (int) ($byStatus[WaCampaignRecipient::STATUS_SENT] ?? 0),
            'failed' => (int) ($byStatus[WaCampaignRecipient::STATUS_FAILED] ?? 0),
            'skipped' => (int) ($byStatus[WaCampaignRecipient::STATUS_SKIPPED] ?? 0)
                + (int) ($byStatus[WaCampaignRecipient::STATUS_CANCELLED] ?? 0),
            'basis' => 'wa_campaign_recipients rows on campaigns created inside the window',
        ];
    }

    /**
     * Who did what, from the sends they personally started.
     *
     * Replies are attributed to the chat's assignee rather than to a message row,
     * because an automation or an invoice PDF also writes outbound rows with no
     * `sent_by` — crediting those to a person would invent performance.
     *
     * @return list<array<string, mixed>>
     */
    private function employeesBlock(?User $user, Carbon $since, int $rangeDays): array
    {
        $rows = WaMessage::query()
            ->where('direction', WaMessage::DIRECTION_OUT)
            ->where('created_at', '>=', $since)
            ->whereNotNull('sent_by')
            ->selectRaw('sent_by, count(*) as sent')
            ->groupBy('sent_by')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $delivered = $this->sendsByStatus($since, [WaMessage::STATUS_DELIVERED, WaMessage::STATUS_READ]);
        $failed = $this->sendsByStatus($since, [WaMessage::STATUS_FAILED]);

        // Answered chats and their reply times come from the thread snapshot, and
        // the minutes are averaged in PHP: TIMESTAMPDIFF is MySQL only, and a
        // leaderboard that works in production but throws under the test suite is a
        // leaderboard nobody can prove.
        $chats = WaConversation::query()
            ->visibleTo($user)
            ->whereNotNull('assignee_id')
            ->whereNotNull('first_outbound_at')
            ->where('first_outbound_at', '>=', $since)
            ->get(['assignee_id', 'first_inbound_at', 'first_outbound_at'])
            ->groupBy('assignee_id')
            ->map(fn ($group) => [
                'chats' => $group->count(),
                'avg_reply' => $this->averageReplyMinutes($group),
            ]);

        $names = User::query()->whereIn('id', $rows->pluck('sent_by'))->pluck('name', 'id');

        return $rows
            ->sortByDesc('sent')
            ->take(8)
            ->map(function ($row) use ($chats, $names, $delivered, $failed): array {
                $id = (int) $row->sent_by;
                $stats = $chats->get($id);

                return [
                    'id' => $id,
                    'name' => $names[$id] ?? 'Former employee',
                    'sent' => (int) $row->sent,
                    'delivered' => (int) ($delivered[$id] ?? 0),
                    'failed' => (int) ($failed[$id] ?? 0),
                    'chats_answered' => (int) ($stats['chats'] ?? 0),
                    'avg_first_reply_minutes' => $stats['avg_reply'] ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Outbound rows per person, restricted to the statuses that mean something.
     *
     * @param  list<string>  $statuses
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function sendsByStatus(Carbon $since, array $statuses)
    {
        return WaMessage::query()
            ->where('direction', WaMessage::DIRECTION_OUT)
            ->where('created_at', '>=', $since)
            ->whereNotNull('sent_by')
            ->whereIn('status', $statuses)
            ->selectRaw('sent_by, count(*) as c')
            ->groupBy('sent_by')
            ->pluck('c', 'sent_by');
    }

    /**
     * Mean first-reply time across chats that have both halves.
     *
     * @param  \Illuminate\Support\Collection<int, WaConversation>  $group
     */
    private function averageReplyMinutes($group): ?int
    {
        $minutes = $group
            ->whereNotNull('first_inbound_at')
            ->map(fn (WaConversation $c) => $c->first_inbound_at->diffInMinutes($c->first_outbound_at, false))
            ->filter(fn ($m) => $m >= 0);

        return $minutes->isEmpty() ? null : (int) round($minutes->avg());
    }

    /**
     * Day-by-day volume, zero-filled so the chart's x-axis is honest.
     *
     * A gap in the data must look like a gap, not like the line jumped. Days the
     * office was closed therefore show 0 rather than being omitted.
     *
     * @return list<array<string, mixed>>
     */
    private function trendBlock(?User $user, Carbon $since, int $rangeDays): array
    {
        $rows = $this->messages($user, $since, null)
            ->selectRaw('date(created_at) as day, direction, count(*) as c')
            ->groupBy('day', 'direction')
            ->get();

        $byDay = [];

        foreach ($rows as $row) {
            $byDay[(string) $row->day][$row->direction] = (int) $row->c;
        }

        $series = [];

        for ($i = 0; $i < $rangeDays; $i++) {
            $day = (clone $since)->addDays($i)->toDateString();

            $series[] = [
                'date' => $day,
                'label' => Carbon::parse($day)->format('d M'),
                'inbound' => (int) ($byDay[$day]['in'] ?? 0),
                'outbound' => (int) ($byDay[$day]['out'] ?? 0),
            ];
        }

        return $series;
    }

    private function messages(?User $user, Carbon $since, ?int $employeeId): Builder
    {
        $visible = WaConversation::query()->visibleTo($user)->select('id');

        $query = WaMessage::query()
            ->where('created_at', '>=', $since)
            ->where(function (Builder $w) use ($visible): void {
                $w->whereIn('conversation_id', $visible)
                    ->orWhereNull('conversation_id');
            });

        if ($employeeId !== null) {
            $query->where('sent_by', $employeeId);
        }

        return $query;
    }
}
