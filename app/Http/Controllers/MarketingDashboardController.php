<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadSegment;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * The one screen that answers "is the mail actually going out, and to whom".
 *
 * Every number here is a count of rows some other phase already writes
 * (recipients, suppressions, segments, leads). Nothing is estimated, and the two
 * things no code writes yet — opens and clicks — are named as unmeasured instead
 * of being rendered as zeros. A marketing dashboard that shows 0% open rate is
 * worse than no dashboard: it reads like a result.
 *
 * Scope follows the same rule as the per-sender daily budget (D25): an admin sees
 * the whole mailbox, everyone else sees the sends they started. Lead and
 * follow-up counts go through applyDataScope so the audience card cannot show a
 * salesperson leads they may not see.
 */
class MarketingDashboardController extends Controller
{
    private const WINDOW_DAYS = 7;

    public function index(Request $request): View|JsonResponse
    {
        $user = $request->user();
        $since = now()->subDays(self::WINDOW_DAYS);

        // Bound subquery: "recipients of campaigns this viewer owns". Written as
        // a closure the same way MarketingCampaignService states the daily cap,
        // so the two cannot drift apart. Untyped on purpose: whereIn() hands the
        // closure the base query builder, not the Eloquent one.
        $ownedCampaignIds = function ($query) use ($user): void {
            $query->select('id')->from('marketing_campaigns');
            if (! $user->isAdmin()) {
                $query->where('created_by', $user->id);
            }
        };

        $recipients = fn (): Builder => MarketingCampaignRecipient::query()
            ->whereIn('marketing_campaign_id', $ownedCampaignIds);

        $sent7 = $recipients()
            ->where('status', MarketingCampaignRecipient::STATUS_SENT)
            ->where('sent_at', '>=', $since)
            ->count();

        $skipped7 = $recipients()
            ->where('status', MarketingCampaignRecipient::STATUS_SKIPPED)
            ->where('created_at', '>=', $since)
            ->count();

        $failed7 = $recipients()
            ->where('status', MarketingCampaignRecipient::STATUS_FAILED)
            ->where('created_at', '>=', $since)
            ->count();

        // Rows still owed work. Scheduled campaigns are P7, so today this is the
        // tail of a one-click or bulk send whose batches have not drained.
        $queued = $recipients()
            ->whereIn('status', [MarketingCampaignRecipient::STATUS_PENDING, MarketingCampaignRecipient::STATUS_SENDING])
            ->count();

        $skipReasons = $this->skipReasons($recipients, $since);
        $audience = $this->audience($user);
        $segments = $this->segments($user);
        $suppressions = $this->suppressions($recipients);
        $templates = $this->templates($since);
        $recentSends = $this->recentSends($user);

        if ($this->wantsJson($request)) {
            $kindLabels = [
                MarketingCampaign::KIND_ONE_CLICK => 'One-click',
                MarketingCampaign::KIND_FOLLOWUP => 'Bulk follow-up',
                MarketingCampaign::KIND_CAMPAIGN => 'Campaign',
            ];

            return response()->json([
                'success' => true,
                'data' => [
                    'windowDays' => self::WINDOW_DAYS,
                    'marketingEnabled' => (bool) config('marketing.enabled'),
                    'maxAttempts' => (int) config('marketing.max_attempts'),
                    'transport' => $this->transportSummary(),
                    'isAdmin' => $user->isAdmin(),
                    'sentToday' => $recipients()
                        ->where('status', MarketingCampaignRecipient::STATUS_SENT)
                        ->where('sent_at', '>=', now()->startOfDay())
                        ->count(),
                    'dailyCap' => $this->dailyCapSummary($user),
                    'sent7' => $sent7,
                    'skipped7' => $skipped7,
                    'failed7' => $failed7,
                    'queued' => $queued,
                    'skipReasons' => $skipReasons->map(fn ($count, $reason) => [
                        'reason' => $reason,
                        'label' => MarketingCampaignRecipient::skipReasonWords($reason),
                        'count' => (int) $count,
                    ])->values(),
                    'emailedFollowups7' => $recipients()
                        ->where('status', MarketingCampaignRecipient::STATUS_SENT)
                        ->whereNotNull('lead_followup_id')
                        ->where('sent_at', '>=', $since)
                        ->count(),
                    'overdueFollowups' => $this->overdueFollowups($user),
                    'audience' => $audience,
                    'segments' => $segments->map(fn (LeadSegment $segment) => [
                        'id' => $segment->id,
                        'name' => $segment->name,
                        'is_shared' => (bool) $segment->is_shared,
                        'last_count' => $segment->last_count,
                    ])->values(),
                    'suppressions' => $suppressions,
                    'templates' => $templates->map(fn (MarketingTemplate $template) => [
                        'id' => $template->id,
                        'name' => $template->name,
                        'is_active' => (bool) $template->is_active,
                        'sent_7d_count' => (int) $template->sent_7d_count,
                    ])->values(),
                    'recentSends' => $recentSends->map(fn (MarketingCampaign $campaign) => [
                        'id' => $campaign->id,
                        'name' => $campaign->name,
                        'kind' => $campaign->kind,
                        'kind_label' => $kindLabels[$campaign->kind] ?? $campaign->kind,
                        'status' => $campaign->status,
                        'status_label' => ucfirst($campaign->status),
                        'sent_count' => (int) $campaign->sent_count,
                        'skipped_count' => (int) $campaign->skipped_count,
                        'failed_count' => (int) $campaign->failed_count,
                        'recipient_count' => (int) $campaign->recipient_count,
                        'template_name' => $campaign->template?->name,
                        'creator_name' => $campaign->creator?->name,
                        'when' => ($campaign->started_at ?: $campaign->created_at)?->format('d M Y, H:i'),
                    ])->values(),
                ],
            ]);
        }

        return view('marketing.dashboard', [
            'windowDays' => self::WINDOW_DAYS,
            'marketingEnabled' => (bool) config('marketing.enabled'),
            'transport' => $this->transportSummary(),
            'sentToday' => $recipients()
                ->where('status', MarketingCampaignRecipient::STATUS_SENT)
                ->where('sent_at', '>=', now()->startOfDay())
                ->count(),
            'dailyCap' => $this->dailyCapSummary($user),
            'sent7' => $sent7,
            'skipped7' => $skipped7,
            'failed7' => $failed7,
            'queued' => $queued,
            'skipReasons' => $skipReasons,
            'emailedFollowups7' => $recipients()
                ->where('status', MarketingCampaignRecipient::STATUS_SENT)
                ->whereNotNull('lead_followup_id')
                ->where('sent_at', '>=', $since)
                ->count(),
            'overdueFollowups' => $this->overdueFollowups($user),
            'audience' => $audience,
            'segments' => $segments,
            'suppressions' => $suppressions,
            'templates' => $templates,
            'recentSends' => $recentSends,
        ]);
    }

    private function wantsJson(Request $request): bool
    {
        return $request->wantsJson() || $request->ajax();
    }

    /**
     * Which mailbox the mail leaves from, stated rather than assumed — the whole
     * point of this tool is that it rides the already-configured Hostinger
     * account, so the screen that reports sending must report the route too.
     *
     * @return array{transport: string, host: string, from_name: string|null, from_email: string|null}
     */
    private function transportSummary(): array
    {
        $mailer = (array) config('mail.mailers.marketing_smtp', []);

        return [
            'transport' => (string) ($mailer['transport'] ?? 'smtp'),
            'host' => (string) ($mailer['host'] ?? ''),
            'from_name' => config('mail.marketing_from.name'),
            'from_email' => config('mail.marketing_from.address'),
        ];
    }

    /**
     * @return array{cap: int, used: int, left: int|null}|null  null when uncapped
     */
    private function dailyCapSummary(User $user): ?array
    {
        $cap = (int) config('marketing.per_user_daily_cap', 0);

        if ($cap <= 0 || $user->isAdmin()) {
            return null;
        }

        $used = MarketingCampaignRecipient::query()
            ->where('status', MarketingCampaignRecipient::STATUS_SENT)
            ->where('sent_at', '>=', now()->startOfDay())
            ->whereIn('marketing_campaign_id', function ($query) use ($user): void {
                $query->select('id')->from('marketing_campaigns')->where('created_by', $user->id);
            })
            ->count();

        return ['cap' => $cap, 'used' => $used, 'left' => max(0, $cap - $used)];
    }

    /**
     * A skipped row is not an error: cooldown, suppression and "not yours" are
     * all correct outcomes. Listing the reasons separately is what turns a
     * headline number of 40-into-200 into "38 of them had already been mailed".
     *
     * @return \Illuminate\Support\Collection<string, int>
     */
    private function skipReasons(callable $recipients, Carbon $since): \Illuminate\Support\Collection
    {
        return $recipients()
            ->where('status', MarketingCampaignRecipient::STATUS_SKIPPED)
            ->where('created_at', '>=', $since)
            ->whereNotNull('skip_reason')
            ->selectRaw('skip_reason, count(*) as aggregate')
            ->groupBy('skip_reason')
            ->orderByDesc('aggregate')
            ->pluck('aggregate', 'skip_reason');
    }

    /**
     * @return array{total: int, added7: int, addedPrev7: int, noEmail: int}
     */
    private function audience(User $user): array
    {
        $scoped = fn (): Builder => Lead::query()->applyDataScope($user, 'leads');

        $added7 = $scoped()->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))->count();
        $addedPrev = $scoped()
            ->whereBetween('created_at', [now()->subDays(self::WINDOW_DAYS * 2), now()->subDays(self::WINDOW_DAYS)])
            ->count();

        return [
            'total' => $scoped()->count(),
            'added7' => $added7,
            'addedPrev7' => $addedPrev,
            // Mailing a segment of "everyone" silently excludes these, so the
            // size of that exclusion belongs next to the audience number. The
            // empty string is spelled out because Leads.email is NOT NULL and a
            // partial import leaves '', not null.
            'noEmail' => $scoped()->where(fn (Builder $w) => $w->whereNull('email')->orWhere('email', '=', ''))->count(),
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, LeadSegment>
     */
    private function segments(User $user): \Illuminate\Support\Collection
    {
        return LeadSegment::query()
            ->visibleTo($user)
            ->with('creator:id,name')
            ->latest('id')
            ->limit(6)
            ->get();
    }

    /**
     * @return array{total: int, unsubscribed: int, bounced: int, manual: int, hitByMySends: int}
     */
    private function suppressions(callable $recipients): array
    {
        // Every number beside this one is about mail, so the list is read as the
        // do-not-mail list. WhatsApp opt-outs live on the suppressions screen,
        // where the channel is a column.
        $byReason = MarketingSuppression::query()
            ->where('channel', MarketingSuppression::CHANNEL_EMAIL)
            ->selectRaw('reason, count(*) as aggregate')
            ->groupBy('reason')
            ->pluck('aggregate', 'reason');

        return [
            'total' => (int) $byReason->sum(),
            'unsubscribed' => (int) ($byReason[MarketingSuppression::REASON_UNSUBSCRIBED] ?? 0),
            'bounced' => (int) ($byReason[MarketingSuppression::REASON_BOUNCED] ?? 0),
            'manual' => (int) ($byReason[MarketingSuppression::REASON_MANUAL] ?? 0),
            // The addresses this viewer's own sends were refused because the
            // lead had taken itself off the list — the number that tells you a
            // segment is stale.
            'hitByMySends' => $recipients()
                ->where('skip_reason', MarketingCampaignRecipient::SKIP_SUPPRESSED)
                ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))
                ->count(),
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, MarketingTemplate>
     */
    private function templates(Carbon $since): \Illuminate\Support\Collection
    {
        return MarketingTemplate::query()
            ->withCount([
                'recipients as sent_7d_count' => fn (Builder $q) => $q
                    ->where('status', MarketingCampaignRecipient::STATUS_SENT)
                    ->where('sent_at', '>=', $since),
            ])
            ->orderByDesc('sent_7d_count')
            ->orderBy('name')
            ->limit(6)
            ->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, MarketingCampaign>
     */
    private function recentSends(User $user): \Illuminate\Support\Collection
    {
        return MarketingCampaign::query()
            ->when(! $user->isAdmin(), fn (Builder $q) => $q->where('created_by', $user->id))
            ->with(['template:id,name', 'creator:id,name'])
            ->latest('id')
            ->limit(8)
            ->get();
    }

    /**
     * Pending follow-ups already past their date. Real because it reads the same
     * columns the calendar does; useful because the bulk follow-up mail is the
     * one action that clears it.
     */
    private function overdueFollowups(User $user): int
    {
        return LeadFollowup::query()
            ->applyDataScope($user, 'followups')
            ->where('status', 'pending')
            ->where('followup_date', '<', now())
            ->count();
    }
}
