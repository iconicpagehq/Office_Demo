<?php

namespace App\Http\Controllers\Api;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\LeadSheet;
use App\Models\User;
use App\Rbac\DataScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeadSheetController extends BaseApiController
{
    private const STATUS_META = [
        'new' => ['label' => 'New', 'color' => '#3b82f6'],
        'contacted' => ['label' => 'Called', 'color' => '#06b6d4'],
        'follow_up' => ['label' => 'Called not picked', 'color' => '#f59e0b'],
        'interested' => ['label' => 'Zoom meet done', 'color' => '#8b5cf6'],
        'qualified' => ['label' => 'Quotation proposal sent', 'color' => '#d946ef'],
        'won' => ['label' => 'Won', 'color' => '#10b981'],
        'lost' => ['label' => 'Dead', 'color' => '#f43f5e'],
    ];

    /**
     * List lead sheets with per-sheet KPIs, segmented status breakdowns, and assignees.
     * Uses SQL GROUP BY aggregation so 10,000–100,000+ leads stay instant with tiny RAM.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();
        $search = trim((string) $request->query('search', ''));
        $assignedToFilter = $request->filled('assigned_to') ? (int) $request->query('assigned_to') : null;

        // 1. Aggregate counts & latest update per (lead_sheet_id, status) in SQL
        $statusRows = Lead::query()
            ->applyDataScope($user, 'leads')
            ->select(
                'lead_sheet_id',
                'status',
                DB::raw('COUNT(*) as cnt'),
                DB::raw('MAX(updated_at) as max_updated_at')
            )
            ->groupBy('lead_sheet_id', 'status')
            ->get();

        /** @var array<string, array{counts: array<string, int>, latest_update: ?string}> $sheetAgg */
        $sheetAgg = [];
        foreach ($statusRows as $row) {
            $key = $row->lead_sheet_id !== null ? (string) $row->lead_sheet_id : 'unassigned';
            if (! isset($sheetAgg[$key])) {
                $sheetAgg[$key] = ['counts' => [], 'latest_update' => null];
            }
            $sheetAgg[$key]['counts'][(string) $row->status] = (int) $row->cnt;
            if ($row->max_updated_at && (! $sheetAgg[$key]['latest_update'] || $row->max_updated_at > $sheetAgg[$key]['latest_update'])) {
                $sheetAgg[$key]['latest_update'] = (string) $row->max_updated_at;
            }
        }

        // 2. Distinct assignees per sheet in SQL (avoids loading 10,000 lead rows)
        $assigneePairs = Lead::query()
            ->applyDataScope($user, 'leads')
            ->whereNotNull('assigned_to')
            ->select('lead_sheet_id', 'assigned_to')
            ->distinct()
            ->get();

        $distinctUserIds = $assigneePairs->pluck('assigned_to')->filter()->unique()->values()->all();
        $usersById = empty($distinctUserIds)
            ? collect()
            : User::query()->whereIn('id', $distinctUserIds)->get(['id', 'name', 'avatar'])->keyBy('id');

        /** @var array<string, list<User>> $sheetAssigneesFromLeads */
        $sheetAssigneesFromLeads = [];
        foreach ($assigneePairs as $pair) {
            $key = $pair->lead_sheet_id !== null ? (string) $pair->lead_sheet_id : 'unassigned';
            $u = $usersById->get((int) $pair->assigned_to);
            if ($u) {
                $sheetAssigneesFromLeads[$key][] = $u;
            }
        }

        $sheets = LeadSheet::query()
            ->with(['assignees:id,name,avatar', 'creator:id,name'])
            ->orderByDesc('updated_at')
            ->get();

        $cards = [];
        $totalLeadsAcrossCards = 0;
        $totalWonAcrossCards = 0;

        $teamIds = $user->isManager() && ! $user->isAdmin()
            ? DataScope::teamIds($user)
            : [$user->id];

        foreach ($sheets as $sheet) {
            $key = (string) $sheet->id;
            $agg = $sheetAgg[$key] ?? ['counts' => [], 'latest_update' => null];
            $leadUsers = $sheetAssigneesFromLeads[$key] ?? [];

            // Only Admins see every sheet. Managers & staff only see sheets created by/assigned to them (or their team) or containing visible leads.
            if (! $user->isAdmin()) {
                $isTeamAssignee = $sheet->assignees->pluck('id')->map(fn ($id) => (int) $id)->intersect($teamIds)->isNotEmpty();
                $isTeamCreator = in_array((int) $sheet->created_by, $teamIds, true);
                if (! $isTeamAssignee && ! $isTeamCreator && empty($agg['counts'])) {
                    continue;
                }
            }

            $card = $this->formatSheetCardFromAgg($sheet, $agg['counts'], $agg['latest_update'], $leadUsers, $user);

            if ($search !== '') {
                $haystack = strtolower($card['name'].' '.$card['category'].' '.($card['description'] ?? ''));
                if (! str_contains($haystack, strtolower($search))) {
                    continue;
                }
            }

            if ($assignedToFilter !== null) {
                $matchesAssignee = collect($card['assignees'])->contains('id', $assignedToFilter);
                if (! $matchesAssignee) {
                    continue;
                }
            }

            $totalLeadsAcrossCards += $card['total_leads'];
            $totalWonAcrossCards += $card['won_leads'];
            $cards[] = $card;
        }

        // Virtual sheet for existing/uncategorized leads so none are ever hidden
        $unassignedAgg = $sheetAgg['unassigned'] ?? null;
        if ($unassignedAgg && ! empty($unassignedAgg['counts'])) {
            $virtualCard = $this->formatVirtualUnassignedCardFromAgg(
                $unassignedAgg['counts'],
                $unassignedAgg['latest_update'],
                $sheetAssigneesFromLeads['unassigned'] ?? []
            );

            $matchesSearch = $search === '' || str_contains(strtolower($virtualCard['name'].' '.$virtualCard['category']), strtolower($search));
            $matchesAssignee = $assignedToFilter === null || collect($virtualCard['assignees'])->contains('id', $assignedToFilter);

            if ($matchesSearch && $matchesAssignee) {
                $totalLeadsAcrossCards += $virtualCard['total_leads'];
                $totalWonAcrossCards += $virtualCard['won_leads'];
                $cards[] = $virtualCard;
            }
        }

        return $this->sendResponse([
            'summary' => [
                'sheets_count' => count($cards),
                'leads_count' => $totalLeadsAcrossCards,
                'won_count' => $totalWonAcrossCards,
            ],
            'sheets' => $cards,
            'abilities' => [
                'manage_sheets' => $user->isAdmin() || $user->isManager(),
                'team_dashboard' => $user->isAdmin() || $user->isManager(),
            ],
        ], 'Lead sheets retrieved successfully.');
    }

    /**
     * Create a new lead sheet.
     */
    public function store(Request $request)
    {
        $this->authorize('create', Lead::class);
        $user = $request->user();
        abort_unless($user->isAdmin() || $user->isManager(), 403, 'Only Managers and Admins can create lead sheets.');

        $validated = $request->validate([
            'name' => 'required|string|max:140',
            'category' => 'nullable|string|max:60',
            'color' => 'nullable|in:navy,blue,emerald,amber,purple,rose,teal',
            'description' => 'nullable|string|max:1000',
            'assignee_ids' => 'nullable|array',
            'assignee_ids.*' => 'integer|exists:users,id',
        ]);

        $sheet = LeadSheet::create([
            'name' => trim($validated['name']),
            'category' => trim((string) ($validated['category'] ?? '')) ?: 'General',
            'color' => $validated['color'] ?? 'navy',
            'description' => $validated['description'] ?? null,
            'created_by' => $user->id,
        ]);

        if (! empty($validated['assignee_ids'])) {
            $sheet->assignees()->sync($validated['assignee_ids']);
        }

        $sheet->load('assignees:id,name,avatar', 'creator:id,name');

        return $this->sendResponse(
            $this->formatSheetCardFromAgg($sheet, [], null, [], $user),
            'Lead sheet created successfully.',
            201
        );
    }

    /**
     * Update an existing lead sheet.
     */
    public function update(Request $request, LeadSheet $leadSheet)
    {
        $this->authorize('create', Lead::class);
        $user = $request->user();
        abort_unless($user->isAdmin() || $user->isManager(), 403, 'Only Managers and Admins can edit lead sheets.');
        if (! $user->isAdmin()) {
            $teamIds = DataScope::teamIds($user);
            abort_unless(in_array((int) $leadSheet->created_by, $teamIds, true), 403, 'You cannot edit an Admin lead sheet.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:140',
            'category' => 'nullable|string|max:60',
            'color' => 'nullable|in:navy,blue,emerald,amber,purple,rose,teal',
            'description' => 'nullable|string|max:1000',
            'assignee_ids' => 'nullable|array',
            'assignee_ids.*' => 'integer|exists:users,id',
        ]);

        $leadSheet->update([
            'name' => trim($validated['name']),
            'category' => trim((string) ($validated['category'] ?? '')) ?: 'General',
            'color' => $validated['color'] ?? $leadSheet->color,
            'description' => $validated['description'] ?? null,
        ]);

        if (array_key_exists('assignee_ids', $validated)) {
            $leadSheet->assignees()->sync($validated['assignee_ids'] ?? []);
        }

        $leadSheet->load('assignees:id,name,avatar', 'creator:id,name');

        $statusRows = Lead::query()
            ->applyDataScope($user, 'leads')
            ->where('lead_sheet_id', $leadSheet->id)
            ->select('status', DB::raw('COUNT(*) as cnt'), DB::raw('MAX(updated_at) as max_updated_at'))
            ->groupBy('status')
            ->get();

        $counts = [];
        $latestUpdate = null;
        foreach ($statusRows as $row) {
            $counts[(string) $row->status] = (int) $row->cnt;
            if ($row->max_updated_at && (! $latestUpdate || $row->max_updated_at > $latestUpdate)) {
                $latestUpdate = (string) $row->max_updated_at;
            }
        }

        $leadUserIds = Lead::query()
            ->applyDataScope($user, 'leads')
            ->where('lead_sheet_id', $leadSheet->id)
            ->whereNotNull('assigned_to')
            ->distinct()
            ->pluck('assigned_to')
            ->all();
        $leadUsers = empty($leadUserIds)
            ? []
            : User::query()->whereIn('id', $leadUserIds)->get(['id', 'name', 'avatar'])->all();

        return $this->sendResponse(
            $this->formatSheetCardFromAgg($leadSheet, $counts, $latestUpdate, $leadUsers, $user),
            'Lead sheet updated successfully.'
        );
    }

    /**
     * Delete a lead sheet (leads remain intact as unsorted).
     */
    public function destroy(Request $request, LeadSheet $leadSheet)
    {
        $this->authorize('delete', Lead::class);
        $user = $request->user();
        if (! $user->isAdmin()) {
            $teamIds = DataScope::teamIds($user);
            abort_unless(in_array((int) $leadSheet->created_by, $teamIds, true), 403, 'You cannot delete an Admin lead sheet.');
        }

        $leadSheet->delete();

        return $this->sendResponse([], 'Lead sheet deleted.');
    }

    /**
     * Manager & Admin Team Dashboard for Sales Leads.
     * Powered by SQL GROUP BY aggregates so 10k–100k+ leads load in milliseconds.
     */
    public function teamDashboard(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();

        if (! $user->isAdmin() && ! $user->isManager()) {
            abort(403, 'Team Dashboard is available to Managers and Admins.');
        }

        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $weekStart = $now->copy()->startOfWeek();
        $monthStart = $now->copy()->startOfMonth();
        $monthStartStr = $monthStart->format('Y-m-d H:i:s');

        $wonStatuses = ['converted', 'won'];
        $hotStatuses = ['interested', 'qualified'];
        $warmStatuses = ['follow_up', 'interested', 'qualified'];
        $closedStatuses = ['converted', 'won', 'lost'];

        // 1. Overall KPI aggregates across scoped leads (1 SQL query)
        $overallRows = Lead::query()
            ->applyDataScope($user, 'leads')
            ->select(
                'status',
                DB::raw('COUNT(*) as cnt'),
                DB::raw('SUM(CASE WHEN updated_at >= ? THEN 1 ELSE 0 END) as month_cnt')
            )
            ->addBinding($monthStartStr, 'select')
            ->groupBy('status')
            ->get();

        $totalLeads = 0;
        $openLeadsCount = 0;
        $hotLeadsCount = 0;
        $wonOverall = 0;
        $wonThisMonth = 0;

        foreach ($overallRows as $row) {
            $st = (string) $row->status;
            $cnt = (int) $row->cnt;
            $totalLeads += $cnt;
            if (! in_array($st, $closedStatuses, true)) {
                $openLeadsCount += $cnt;
            }
            if (in_array($st, $hotStatuses, true)) {
                $hotLeadsCount += $cnt;
            }
            if (in_array($st, $wonStatuses, true)) {
                $wonOverall += $cnt;
                $wonThisMonth += (int) $row->month_cnt;
            }
        }

        // 2. Per-rep status breakdown in SQL (1 SQL query)
        $repStatusRows = Lead::query()
            ->applyDataScope($user, 'leads')
            ->whereNotNull('assigned_to')
            ->select(
                'assigned_to',
                'status',
                DB::raw('COUNT(*) as cnt'),
                DB::raw('SUM(CASE WHEN updated_at >= ? THEN 1 ELSE 0 END) as month_cnt')
            )
            ->addBinding($monthStartStr, 'select')
            ->groupBy('assigned_to', 'status')
            ->get();

        /** @var array<int, array{total: int, won_total: int, won_month: int, warm: int, dead: int, hot: int}> $repStats */
        $repStats = [];
        foreach ($repStatusRows as $row) {
            $uid = (int) $row->assigned_to;
            $st = (string) $row->status;
            $cnt = (int) $row->cnt;
            if (! isset($repStats[$uid])) {
                $repStats[$uid] = ['total' => 0, 'won_total' => 0, 'won_month' => 0, 'warm' => 0, 'dead' => 0, 'hot' => 0];
            }
            $repStats[$uid]['total'] += $cnt;
            if (in_array($st, $wonStatuses, true)) {
                $repStats[$uid]['won_total'] += $cnt;
                $repStats[$uid]['won_month'] += (int) $row->month_cnt;
            }
            if (in_array($st, $warmStatuses, true)) {
                $repStats[$uid]['warm'] += $cnt;
            }
            if (in_array($st, $hotStatuses, true)) {
                $repStats[$uid]['hot'] += $cnt;
            }
            if ($st === 'lost') {
                $repStats[$uid]['dead'] += $cnt;
            }
        }

        // 3. Per-rep distinct lead sheets, never_called, without_notes (3 compact aggregate queries)
        $distinctSheetsByUser = Lead::query()
            ->applyDataScope($user, 'leads')
            ->whereNotNull('assigned_to')
            ->whereNotNull('lead_sheet_id')
            ->select('assigned_to', DB::raw('COUNT(DISTINCT lead_sheet_id) as cnt'))
            ->groupBy('assigned_to')
            ->pluck('cnt', 'assigned_to');

        $neverCalledByUser = Lead::query()
            ->applyDataScope($user, 'leads')
            ->whereNotNull('assigned_to')
            ->where('status', 'new')
            ->whereRaw('(SELECT COUNT(*) FROM lead_activities WHERE lead_activities.lead_id = leads.id) <= 1')
            ->select('assigned_to', DB::raw('COUNT(*) as cnt'))
            ->groupBy('assigned_to')
            ->pluck('cnt', 'assigned_to');

        $withoutNotesByUser = Lead::query()
            ->applyDataScope($user, 'leads')
            ->whereNotNull('assigned_to')
            ->whereNotIn('status', $closedStatuses)
            ->whereRaw('NOT EXISTS (SELECT 1 FROM lead_notes WHERE lead_notes.lead_id = leads.id)')
            ->select('assigned_to', DB::raw('COUNT(*) as cnt'))
            ->groupBy('assigned_to')
            ->pluck('cnt', 'assigned_to');

        // 4. Pending follow-ups scoped via whereHas (avoids huge IN (...) clauses)
        $pendingFollowups = LeadFollowup::query()
            ->where('status', 'pending')
            ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
            ->with(['lead:id,name,status,assigned_to,company', 'lead.assignedUser:id,name', 'user:id,name'])
            ->orderBy('followup_date')
            ->limit(250)
            ->get();

        $overdueFollowups = $pendingFollowups->filter(fn (LeadFollowup $f) => $f->followup_date && $f->followup_date->lt($now))->values();
        $dueTodayFollowups = $pendingFollowups->filter(fn (LeadFollowup $f) => $f->followup_date && $f->followup_date->betweenIncluded($todayStart, $todayEnd))->values();

        // 5. Recent week activity counts & latest touch per user in SQL
        $weekActByUser = LeadActivity::query()
            ->where('created_at', '>=', $weekStart)
            ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
            ->select(
                'user_id',
                DB::raw('COUNT(*) as week_cnt'),
                DB::raw('SUM(CASE WHEN created_at >= ? AND created_at <= ? THEN 1 ELSE 0 END) as today_cnt')
            )
            ->addBinding([$todayStart->format('Y-m-d H:i:s'), $todayEnd->format('Y-m-d H:i:s')], 'select')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $latestActivityByUser = LeadActivity::query()
            ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
            ->select('user_id', DB::raw('MAX(created_at) as last_at'))
            ->groupBy('user_id')
            ->pluck('last_at', 'user_id');

        $completedTodayByUser = LeadFollowup::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$todayStart, $todayEnd])
            ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
            ->select('user_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id');

        $callsTodayTotal = (int) $weekActByUser->sum('today_cnt') + (int) $completedTodayByUser->sum();

        // 6. Determine Sales team roster
        if ($user->isAdmin()) {
            $assignedIds = array_keys($repStats);
            $creatorIds = Lead::query()
                ->applyDataScope($user, 'leads')
                ->whereNotNull('created_by')
                ->distinct()
                ->pluck('created_by')
                ->all();
            $leadOwnerIds = array_values(array_unique(array_map('intval', array_merge($assignedIds, $creatorIds))));

            $teamUsers = User::active()
                ->where(function ($q) use ($leadOwnerIds) {
                    $q->whereRaw('LOWER(department) = ?', ['sales']);
                    if (! empty($leadOwnerIds)) {
                        $q->orWhereIn('id', $leadOwnerIds);
                    }
                })
                ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'admin'))
                ->orderBy('name')
                ->get(['id', 'name', 'designation', 'department', 'avatar']);
        } else {
            $teamIds = array_values(array_diff(DataScope::teamIds($user), [$user->id]));
            $teamUsers = User::active()
                ->whereIn('id', empty($teamIds) ? [$user->id] : $teamIds)
                ->orderBy('name')
                ->get(['id', 'name', 'designation', 'department', 'avatar']);
        }

        // Map explicit sheets assigned per user
        $sheetCountsByUser = DB::table('lead_sheet_user')
            ->select('user_id', DB::raw('COUNT(DISTINCT lead_sheet_id) as cnt'))
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id');

        // Per-rep cards
        $teamCards = [];
        foreach ($teamUsers as $rep) {
            $uid = (int) $rep->id;
            $s = $repStats[$uid] ?? ['total' => 0, 'won_total' => 0, 'won_month' => 0, 'warm' => 0, 'dead' => 0, 'hot' => 0];

            $repTotal = $s['total'];
            $repWonTotal = $s['won_total'];
            $repWonMonth = $s['won_month'];
            $repWarm = $s['warm'];
            $repDead = $s['dead'];
            $repOpen = max(0, $repTotal - $repWonTotal - $repDead);
            $repHot = $s['hot'];

            $repNeverCalled = (int) ($neverCalledByUser[$uid] ?? 0);
            $repWithoutNotes = (int) ($withoutNotesByUser[$uid] ?? 0);

            $repOverdue = $overdueFollowups->filter(
                fn (LeadFollowup $f) => (int) ($f->lead?->assigned_to ?? 0) === $uid || (int) $f->user_id === $uid
            );
            $repMissedCount = $repOverdue->count();

            $actRow = $weekActByUser->get($uid);
            $repCallsWeek = (int) ($actRow->week_cnt ?? 0);
            $repCallsToday = (int) ($actRow->today_cnt ?? 0) + (int) ($completedTodayByUser[$uid] ?? 0);

            $sheetsCount = max((int) ($sheetCountsByUser[$uid] ?? 0), (int) ($distinctSheetsByUser[$uid] ?? 0));

            $lastAtRaw = $latestActivityByUser[$uid] ?? null;
            $lastAt = $lastAtRaw ? Carbon::parse($lastAtRaw) : null;
            $isActiveRecently = $lastAt !== null && $lastAt->gte($now->copy()->subHours(24));

            $convRate = $repTotal > 0 ? round(($repWonTotal / $repTotal) * 100) : 0;

            $teamCards[] = [
                'id' => $rep->id,
                'name' => $rep->name,
                'designation' => $rep->designation ?: 'Sales',
                'avatar_url' => $rep->avatar_url,
                'sheets_count' => $sheetsCount,
                'is_active_recently' => $isActiveRecently,
                'last_activity_label' => $lastAt ? 'Active '.$lastAt->diffForHumans() : 'No activity yet',
                'total_leads' => $repTotal,
                'calls_week' => $repCallsWeek,
                'calls_today' => $repCallsToday,
                'missed_followups' => $repMissedCount,
                'won_this_month' => $repWonMonth,
                'won_total' => $repWonTotal,
                'conversion_rate' => $convRate,
                'hot_leads' => $repHot,
                'breakdown' => [
                    'won' => $repWonTotal,
                    'warm' => $repWarm,
                    'open' => $repOpen,
                    'dead' => $repDead,
                ],
                'never_called' => $repNeverCalled,
                'without_notes' => $repWithoutNotes,
                'first_overdue_lead' => $repOverdue->first()?->lead?->name,
            ];
        }

        usort($teamCards, fn (array $a, array $b) => ($b['total_leads'] <=> $a['total_leads']) ?: strcasecmp($a['name'], $b['name']));

        $suggestions = $this->buildSmartSuggestions($teamCards, $overdueFollowups->count());

        $urgentFollowups = $overdueFollowups->concat($dueTodayFollowups)->unique('id')->take(12)->values();
        $needsActionItems = $urgentFollowups->map(function (LeadFollowup $f) use ($now) {
            $due = $f->followup_date;
            $isOverdue = $due !== null && $due->lt($now);
            $daysLate = $isOverdue ? max(1, (int) $due->diffInDays($now)) : 0;
            $dueText = $isOverdue
                ? 'Follow-up was due '.$due->format('j M').' — '.$daysLate.' '.($daysLate === 1 ? 'day' : 'days').' late'
                : 'Due today at '.($due ? $due->format('h:i A') : '');

            return [
                'id' => $f->id,
                'lead_id' => $f->lead_id,
                'lead_name' => $f->lead?->name ?? 'Lead',
                'assignee_name' => $f->lead?->assignedUser?->name ?? $f->user?->name ?? 'Unassigned',
                'due_text' => $dueText,
                'is_overdue' => $isOverdue,
                'days_late' => $daysLate,
                'href' => '/leads/'.$f->lead_id,
            ];
        })->all();

        return $this->sendResponse([
            'kpis' => [
                'open_leads' => $openLeadsCount,
                'total_leads' => $totalLeads,
                'hot_leads' => $hotLeadsCount,
                'missed_followups' => $overdueFollowups->count(),
                'calls_today' => $callsTodayTotal,
                'followups_due_today' => $dueTodayFollowups->count(),
                'won_this_month' => $wonThisMonth,
                'won_overall' => $wonOverall,
            ],
            'team' => $teamCards,
            'suggestions' => $suggestions,
            'needs_action_now' => [
                'total' => $overdueFollowups->count() + $dueTodayFollowups->count(),
                'items' => $needsActionItems,
            ],
        ], 'Sales team dashboard loaded.');
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<User>  $leadUsers
     */
    private function formatSheetCardFromAgg(LeadSheet $sheet, array $counts, ?string $latestLeadUpdate, array $leadUsers, User $user): array
    {
        $stats = $this->computeSheetStatsFromCounts($counts);

        $assigneeMap = [];
        foreach ($sheet->assignees as $member) {
            $assigneeMap[$member->id] = [
                'id' => $member->id,
                'name' => $member->name,
                'avatar_url' => $member->avatar_url,
            ];
        }
        foreach ($leadUsers as $member) {
            if (! isset($assigneeMap[$member->id])) {
                $assigneeMap[$member->id] = [
                    'id' => $member->id,
                    'name' => $member->name,
                    'avatar_url' => $member->avatar_url,
                ];
            }
        }

        $updatedAt = $sheet->updated_at;
        if ($latestLeadUpdate && (! $updatedAt || Carbon::parse($latestLeadUpdate)->gt($updatedAt))) {
            $updatedAt = Carbon::parse($latestLeadUpdate);
        }

        return [
            'id' => $sheet->id,
            'name' => $sheet->name,
            'category' => strtoupper($sheet->category ?: 'GENERAL'),
            'category_raw' => $sheet->category ?: 'General',
            'color' => $sheet->color ?: 'navy',
            'description' => $sheet->description,
            'is_virtual' => false,
            'is_mine' => (int) $sheet->created_by === (int) $user->id,
            'created_by' => $sheet->created_by,
            'creator_name' => $sheet->creator?->name,
            'total_leads' => $stats['total'],
            'open_leads' => $stats['open'],
            'won_leads' => $stats['won'],
            'status_breakdown' => $stats['breakdown'],
            'assignees' => array_values($assigneeMap),
            'explicit_assignee_ids' => $sheet->assignees->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'updated_at' => optional($updatedAt)->toIso8601String(),
            'updated_human' => $updatedAt ? $updatedAt->diffForHumans() : 'just now',
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<User>  $leadUsers
     */
    private function formatVirtualUnassignedCardFromAgg(array $counts, ?string $latestUpdate, array $leadUsers): array
    {
        $stats = $this->computeSheetStatsFromCounts($counts);
        $assigneeMap = [];
        foreach ($leadUsers as $member) {
            if (! isset($assigneeMap[$member->id])) {
                $assigneeMap[$member->id] = [
                    'id' => $member->id,
                    'name' => $member->name,
                    'avatar_url' => $member->avatar_url,
                ];
            }
        }

        $updatedAt = $latestUpdate ? Carbon::parse($latestUpdate) : null;

        return [
            'id' => 'unassigned',
            'name' => 'General / Unsorted Leads',
            'category' => 'GENERAL',
            'category_raw' => 'General',
            'color' => 'blue',
            'description' => 'Existing and imported leads not yet placed into a custom sheet.',
            'is_virtual' => true,
            'is_mine' => false,
            'created_by' => null,
            'creator_name' => null,
            'total_leads' => $stats['total'],
            'open_leads' => $stats['open'],
            'won_leads' => $stats['won'],
            'status_breakdown' => $stats['breakdown'],
            'assignees' => array_values($assigneeMap),
            'explicit_assignee_ids' => [],
            'updated_at' => optional($updatedAt)->toIso8601String(),
            'updated_human' => $updatedAt ? $updatedAt->diffForHumans() : 'recently',
        ];
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function computeSheetStatsFromCounts(array $counts): array
    {
        $total = array_sum($counts);
        $won = (int) ($counts['converted'] ?? 0) + (int) ($counts['won'] ?? 0);
        $lost = (int) ($counts['lost'] ?? 0);
        $open = max(0, $total - $won - $lost);

        $breakdown = [];
        foreach (self::STATUS_META as $key => $meta) {
            $cnt = (int) ($counts[$key] ?? 0);
            if ($cnt > 0) {
                $breakdown[] = [
                    'key' => $key,
                    'label' => $meta['label'],
                    'count' => $cnt,
                    'color' => $meta['color'],
                ];
            }
        }

        usort($breakdown, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return [
            'total' => $total,
            'open' => $open,
            'won' => $won,
            'breakdown' => $breakdown,
        ];
    }

    /**
     * Generate concise live coaching insights for the Manager Team Dashboard.
     *
     * @param  list<array<string, mixed>>  $teamCards
     * @return list<string>
     */
    private function buildSmartSuggestions(array $teamCards, int $totalOverdue): array
    {
        if (empty($teamCards)) {
            return ['No sales team members assigned yet. Add leads or assign reps to unlock live team coaching insights.'];
        }

        $insights = [];

        $byWins = $teamCards;
        usort($byWins, fn ($a, $b) => $b['won_total'] <=> $a['won_total']);
        $top = $byWins[0];
        $topFirst = strtok($top['name'], ' ') ?: $top['name'];
        if ($top['won_total'] > 0 && $top['never_called'] > 0) {
            $insights[] = "{$topFirst} leads with {$top['won_total']} ".($top['won_total'] === 1 ? 'win' : 'wins')." but has {$top['never_called']} leads never called — needs action.";
        } elseif ($top['won_total'] > 0) {
            $insights[] = "{$topFirst} leads the team with {$top['won_total']} converted ".($top['won_total'] === 1 ? 'lead' : 'leads')." ({$top['conversion_rate']}% conversion).";
        }

        $withMissed = array_values(array_filter($teamCards, fn ($r) => $r['missed_followups'] > 0));
        usort($withMissed, fn ($a, $b) => $b['missed_followups'] <=> $a['missed_followups']);

        foreach (array_slice($withMissed, 0, 2) as $rep) {
            $first = strtok($rep['name'], ' ') ?: $rep['name'];
            if ($rep['hot_leads'] > 0 && $rep['first_overdue_lead']) {
                $insights[] = "{$first} has {$rep['hot_leads']} hot ".($rep['hot_leads'] === 1 ? 'lead' : 'leads')." and {$rep['missed_followups']} overdue follow-ups, risking {$rep['first_overdue_lead']}.";
            } elseif ($rep['never_called'] > 0) {
                $insights[] = "{$first} slips with {$rep['missed_followups']} overdue follow-ups and {$rep['never_called']} leads never called.";
            } else {
                $insights[] = "{$first} has {$rep['missed_followups']} overdue follow-ups waiting for a callback.";
            }
        }

        if ($totalOverdue > 0 && ! empty($withMissed)) {
            $names = array_map(fn ($r) => strtok($r['name'], ' ') ?: $r['name'], array_slice($withMissed, 0, 2));
            $nameList = implode(' and ', $names);
            $insights[] = "Manager action: push {$nameList} to clear {$totalOverdue} overdue ".($totalOverdue === 1 ? 'follow-up' : 'follow-ups').' today.';
        } else {
            $totalUncalled = array_sum(array_column($teamCards, 'never_called'));
            if ($totalUncalled > 0) {
                $insights[] = "{$totalUncalled} fresh leads across the team haven't been contacted yet — prioritize first-touch calls.";
            } else {
                $insights[] = 'Great discipline: zero overdue follow-ups across the team right now.';
            }
        }

        return array_slice(array_values(array_unique($insights)), 0, 4);
    }

    /**
     * Per-sheet smart briefing, KPIs, overdue/due follow-ups, uncontacted leads, and stage counts.
     */
    public function sheetDashboard(Request $request, string $sheetKey)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();

        $isVirtual = $sheetKey === 'unassigned';
        $sheet = null;
        if (! $isVirtual) {
            if (! ctype_digit($sheetKey)) {
                abort(404, 'Lead sheet not found.');
            }
            $sheet = LeadSheet::with(['assignees:id,name,avatar'])->findOrFail((int) $sheetKey);
        }

        $baseLeads = Lead::query()
            ->applyDataScope($user, 'leads')
            ->when(
                $isVirtual,
                fn ($q) => $q->whereNull('leads.lead_sheet_id'),
                fn ($q) => $q->where('leads.lead_sheet_id', $sheet->id)
            );

        // 1. Stage counts
        $rawCounts = (clone $baseLeads)
            ->select('status', DB::raw('COUNT(*) as cnt'))
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->all();

        $byStatus = [];
        $total = 0;
        foreach (array_keys(self::STATUS_META) as $st) {
            $cnt = (int) ($rawCounts[$st] ?? 0);
            $byStatus[$st] = $cnt;
            $total += $cnt;
        }

        $convertedCount = isset($byStatus['converted']) ? $byStatus['converted'] : (int) ($rawCounts['converted'] ?? 0);
        if (! isset($byStatus['converted'])) {
            $total += $convertedCount;
        }

        $wonTotal = ($byStatus['won'] ?? 0) + $convertedCount;
        $openTotal = max(0, $total - $wonTotal - ($byStatus['lost'] ?? 0));
        $hotWarm = ($byStatus['interested'] ?? 0) + ($byStatus['qualified'] ?? 0);
        $neverCalled = $byStatus['new'] ?? 0;
        $contactedCount = max(0, $total - $neverCalled);

        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $weekStart = $now->copy()->startOfWeek();
        $monthStart = $now->copy()->startOfMonth();

        $wonThisMonth = (clone $baseLeads)
            ->whereIn('status', ['won', 'converted'])
            ->where('updated_at', '>=', $monthStart)
            ->count();

        $contactedThisWeek = (clone $baseLeads)
            ->where('status', '!=', 'new')
            ->where('updated_at', '>=', $weekStart)
            ->count();

        $thisMonthCount = (clone $baseLeads)
            ->where('created_at', '>=', $monthStart)
            ->count();

        $dateRows = (clone $baseLeads)
            ->select(DB::raw('DATE(created_at) as d'), DB::raw('COUNT(*) as cnt'))
            ->whereNotNull('created_at')
            ->groupBy(DB::raw('DATE(created_at)'))
            ->orderBy('d', 'desc')
            ->limit(24)
            ->get();

        $dates = $dateRows->map(function ($row) {
            $dt = Carbon::parse((string) $row->d);

            return [
                'date' => $dt->toDateString(),
                'label' => $dt->format('j M'),
                'day' => $dt->format('D'),
                'count' => (int) $row->cnt,
            ];
        })->values()->all();

        // 2. Follow-ups for leads inside this sheet
        $leadIdsSub = (clone $baseLeads)->select('leads.id');

        $overdueCount = LeadFollowup::query()
            ->whereIn('lead_id', $leadIdsSub)
            ->where('status', 'pending')
            ->where('followup_date', '<', $now)
            ->count();

        $dueTodayCount = LeadFollowup::query()
            ->whereIn('lead_id', $leadIdsSub)
            ->where('status', 'pending')
            ->whereBetween('followup_date', [$todayStart, $todayEnd])
            ->count();

        $overdueFollowups = LeadFollowup::query()
            ->with(['lead:id,name,phone,company,status'])
            ->whereIn('lead_id', $leadIdsSub)
            ->where('status', 'pending')
            ->where('followup_date', '<', $now)
            ->orderBy('followup_date')
            ->limit(15)
            ->get()
            ->map(function (LeadFollowup $f) use ($now) {
                $dt = Carbon::parse($f->followup_date);
                $daysLate = max(0, (int) $dt->startOfDay()->diffInDays($now->copy()->startOfDay()));

                return [
                    'id' => $f->id,
                    'lead_id' => $f->lead_id,
                    'lead_name' => $f->lead?->name ?? 'Lead #' . $f->lead_id,
                    'phone' => $f->lead?->phone,
                    'lead_status' => $f->lead?->status ?? 'new',
                    'followup_type' => $f->followup_type,
                    'followup_date' => $dt->format('j M'),
                    'days_late' => $daysLate,
                    'notes' => $f->agenda ?: $f->description ?: 'Call now and update the sheet',
                ];
            })->values()->all();

        $dueTodayFollowups = LeadFollowup::query()
            ->with(['lead:id,name,phone,company,status'])
            ->whereIn('lead_id', $leadIdsSub)
            ->where('status', 'pending')
            ->whereBetween('followup_date', [$todayStart, $todayEnd])
            ->orderBy('followup_date')
            ->limit(15)
            ->get()
            ->map(fn (LeadFollowup $f) => [
                'id' => $f->id,
                'lead_id' => $f->lead_id,
                'lead_name' => $f->lead?->name ?? 'Lead #' . $f->lead_id,
                'phone' => $f->lead?->phone,
                'lead_status' => $f->lead?->status ?? 'new',
                'followup_type' => $f->followup_type,
                'followup_time' => Carbon::parse($f->followup_date)->format('h:i A'),
                'notes' => $f->agenda ?: $f->description ?: 'Scheduled for today',
            ])->values()->all();

        $completedFollowups = LeadFollowup::query()
            ->with(['lead:id,name,phone,company,status'])
            ->whereIn('lead_id', $leadIdsSub)
            ->where('status', 'completed')
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn (LeadFollowup $f) => [
                'id' => 'fu-'.$f->id,
                'lead_id' => $f->lead_id,
                'lead_name' => $f->lead?->name ?? 'Lead #' . $f->lead_id,
                'phone' => $f->lead?->phone,
                'lead_status' => $f->lead?->status ?? 'contacted',
                'followup_type' => $f->followup_type,
                'completed_human' => optional($f->updated_at)->diffForHumans() ?? '',
                'notes' => $f->outcome ?: $f->notes ?: 'Follow-up completed — open lead to review or add notes',
            ])->values()->all();

        if (count($completedFollowups) === 0) {
            $completedFollowups = LeadActivity::query()
                ->with(['lead:id,name,phone,company,status'])
                ->whereIn('lead_id', $leadIdsSub)
                ->where('activity_type', 'call')
                ->latest('created_at')
                ->limit(10)
                ->get()
                ->map(fn (LeadActivity $act) => [
                    'id' => 'act-'.$act->id,
                    'lead_id' => $act->lead_id,
                    'lead_name' => $act->lead?->name ?? 'Lead #' . $act->lead_id,
                    'phone' => $act->lead?->phone,
                    'lead_status' => $act->lead?->status ?? 'contacted',
                    'followup_type' => 'Call',
                    'completed_human' => optional($act->created_at)->diffForHumans() ?? '',
                    'notes' => $act->description ?: 'Call logged',
                ])->values()->all();
        }

        // 3. Not called yet (status = new)
        $notCalledLeads = (clone $baseLeads)
            ->where('status', 'new')
            ->orderBy('created_at')
            ->limit(15)
            ->get(['id', 'name', 'phone', 'company', 'status', 'created_at'])
            ->map(function (Lead $lead) use ($now) {
                $daysAgo = max(0, (int) Carbon::parse($lead->created_at)->startOfDay()->diffInDays($now->copy()->startOfDay()));

                return [
                    'id' => $lead->id,
                    'name' => $lead->name,
                    'phone' => $lead->phone,
                    'company' => $lead->company,
                    'status' => $lead->status,
                    'days_ago' => $daysAgo,
                ];
            })->values()->all();

        // 4. Smart briefing bullets
        $briefing = [];
        foreach (array_slice($overdueFollowups, 0, 2) as $item) {
            $lateStr = $item['days_late'] > 0 ? "overdue by {$item['days_late']} day" . ($item['days_late'] === 1 ? '' : 's') : 'overdue today';
            $briefing[] = "Call {$item['lead_name']} now — follow-up {$lateStr}.";
        }
        foreach (array_slice($dueTodayFollowups, 0, 2) as $item) {
            $briefing[] = "Follow up with {$item['lead_name']} today ({$item['followup_type']} at {$item['followup_time']}).";
        }
        foreach (array_slice($notCalledLeads, 0, 2) as $item) {
            $age = $item['days_ago'] > 0 ? "added {$item['days_ago']} day" . ($item['days_ago'] === 1 ? '' : 's') . ' ago' : 'added today';
            $briefing[] = "Call {$item['name']} today — never called, {$age}.";
        }
        $briefing[] = "Sheet focus: {$overdueCount} overdue follow-up(s), {$dueTodayCount} due today, {$neverCalled} uncontacted lead(s).";

        // 5. Stage tabs with color & counts
        $stages = [];
        foreach (self::STATUS_META as $key => $meta) {
            $count = $byStatus[$key] ?? 0;
            if ($key === 'won') {
                $count += $byStatus['converted'] ?? 0;
            }
            $stages[] = [
                'key' => $key,
                'label' => $meta['label'],
                'color' => $meta['color'],
                'count' => $count,
            ];
        }

        return $this->sendResponse([
            'sheet' => $isVirtual ? [
                'id' => 'unassigned',
                'name' => 'General / Unsorted Leads',
                'category' => 'general',
                'color' => '#002e79',
                'description' => 'Leads not yet assigned to a dedicated sheet.',
                'is_virtual' => true,
                'assignees' => [],
            ] : [
                'id' => $sheet->id,
                'name' => $sheet->name,
                'category' => $sheet->category,
                'color' => $sheet->color,
                'description' => $sheet->description,
                'is_virtual' => false,
                'assignees' => $sheet->assignees->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'avatar' => $u->avatar,
                ])->values(),
            ],
            'kpis' => [
                'overdue_followups' => $overdueCount,
                'due_today' => $dueTodayCount,
                'hot_warm' => $hotWarm,
                'qualified' => $byStatus['qualified'],
                'never_called' => $neverCalled,
                'contacted' => $contactedCount,
                'contacted_this_week' => $contactedThisWeek,
                'won' => $wonTotal,
                'won_this_month' => $wonThisMonth,
                'this_month' => $thisMonthCount,
                'open' => $openTotal,
                'total' => $total,
            ],
            'dates' => $dates,
            'briefing' => $briefing,
            'overdue_followups' => $overdueFollowups,
            'due_today_followups' => $dueTodayFollowups,
            'completed_followups' => $completedFollowups,
            'not_called_leads' => $notCalledLeads,
            'stages' => $stages,
        ], 'Sheet dashboard loaded.');
    }
}
