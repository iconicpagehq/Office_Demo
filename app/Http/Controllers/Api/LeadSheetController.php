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
        'new' => ['label' => 'New', 'color' => '#002e79'],
        'contacted' => ['label' => 'Contacted', 'color' => '#2563eb'],
        'follow_up' => ['label' => 'Follow Up', 'color' => '#d97706'],
        'interested' => ['label' => 'Interested', 'color' => '#7c3aed'],
        'qualified' => ['label' => 'Qualified', 'color' => '#0891b2'],
        'converted' => ['label' => 'Converted', 'color' => '#0b8a62'],
        'won' => ['label' => 'Won', 'color' => '#10b981'],
        'lost' => ['label' => 'Lost', 'color' => '#dc2626'],
    ];

    /**
     * List lead sheets with per-sheet KPIs, segmented status breakdowns, and assignees.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();
        $search = trim((string) $request->query('search', ''));
        $assignedToFilter = $request->filled('assigned_to') ? (int) $request->query('assigned_to') : null;

        // Scoped leads visible to this user
        $scopedLeads = Lead::query()
            ->applyDataScope($user, 'leads')
            ->with('assignedUser:id,name,avatar')
            ->select('id', 'lead_sheet_id', 'status', 'assigned_to', 'updated_at')
            ->get();

        $leadsBySheet = $scopedLeads->groupBy(fn (Lead $l) => $l->lead_sheet_id ? (string) $l->lead_sheet_id : 'unassigned');

        $sheets = LeadSheet::query()
            ->with(['assignees:id,name,avatar', 'creator:id,name'])
            ->orderByDesc('updated_at')
            ->get();

        $cards = [];
        $totalLeadsAcrossCards = 0;
        $totalWonAcrossCards = 0;

        foreach ($sheets as $sheet) {
            $sheetLeads = $leadsBySheet->get((string) $sheet->id, collect());

            // Non-admin/non-manager staff only see sheets assigned to them or containing their leads
            if (! $user->isAdmin() && ! $user->isManager()) {
                $isExplicitAssignee = $sheet->assignees->contains('id', $user->id);
                if (! $isExplicitAssignee && $sheetLeads->isEmpty() && (int) $sheet->created_by !== (int) $user->id) {
                    continue;
                }
            }

            $card = $this->formatSheetCard($sheet, $sheetLeads, $user);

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
        $unassignedLeads = $leadsBySheet->get('unassigned', collect());
        if ($unassignedLeads->isNotEmpty()) {
            $virtualCard = $this->formatVirtualUnassignedCard($unassignedLeads);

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
            $this->formatSheetCard($sheet, collect(), $user),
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
        $sheetLeads = Lead::query()
            ->applyDataScope($user, 'leads')
            ->where('lead_sheet_id', $leadSheet->id)
            ->with('assignedUser:id,name,avatar')
            ->get();

        return $this->sendResponse(
            $this->formatSheetCard($leadSheet, $sheetLeads, $user),
            'Lead sheet updated successfully.'
        );
    }

    /**
     * Delete a lead sheet (leads remain intact as unsorted).
     */
    public function destroy(Request $request, LeadSheet $leadSheet)
    {
        $this->authorize('delete', Lead::class);

        $leadSheet->delete();

        return $this->sendResponse([], 'Lead sheet deleted.');
    }

    /**
     * Manager & Admin Team Dashboard for Sales Leads.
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

        // Scoped leads
        $leads = Lead::query()
            ->applyDataScope($user, 'leads')
            ->with(['assignedUser:id,name,avatar,designation'])
            ->withCount(['activities', 'notes'])
            ->get();

        $leadIds = $leads->pluck('id')->all();

        // Pending follow-ups on scoped leads
        $pendingFollowups = empty($leadIds)
            ? collect()
            : LeadFollowup::query()
                ->whereIn('lead_id', $leadIds)
                ->where('status', 'pending')
                ->with(['lead:id,name,status,assigned_to,company', 'lead.assignedUser:id,name', 'user:id,name'])
                ->orderBy('followup_date')
                ->get();

        $overdueFollowups = $pendingFollowups->filter(fn (LeadFollowup $f) => $f->followup_date && $f->followup_date->lt($now))->values();
        $dueTodayFollowups = $pendingFollowups->filter(fn (LeadFollowup $f) => $f->followup_date && $f->followup_date->betweenIncluded($todayStart, $todayEnd))->values();

        // Recent call/touch activities this week
        $weekActivities = empty($leadIds)
            ? collect()
            : LeadActivity::query()
                ->whereIn('lead_id', $leadIds)
                ->where('created_at', '>=', $weekStart)
                ->get(['id', 'lead_id', 'user_id', 'activity_type', 'created_at']);

        // Latest activity per user for Active/Inactive badge
        $latestActivityByUser = empty($leadIds)
            ? collect()
            : LeadActivity::query()
                ->whereIn('lead_id', $leadIds)
                ->select('user_id', DB::raw('MAX(created_at) as last_at'))
                ->groupBy('user_id')
                ->pluck('last_at', 'user_id');

        // Completed follow-ups today
        $completedFollowupsToday = empty($leadIds)
            ? collect()
            : LeadFollowup::query()
                ->whereIn('lead_id', $leadIds)
                ->where('status', 'completed')
                ->whereBetween('completed_at', [$todayStart, $todayEnd])
                ->get(['id', 'lead_id', 'user_id', 'completed_at']);

        // Determine Sales team roster
        if ($user->isAdmin()) {
            $leadOwnerIds = $leads
                ->flatMap(fn (Lead $l) => array_filter([$l->assigned_to, $l->created_by]))
                ->unique()
                ->values()
                ->all();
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

        // Map sheets assigned per user
        $sheetCountsByUser = DB::table('lead_sheet_user')
            ->select('user_id', DB::raw('COUNT(DISTINCT lead_sheet_id) as cnt'))
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id');

        // KPI strip totals
        $totalLeads = $leads->count();
        $wonStatuses = ['converted', 'won'];
        $hotStatuses = ['interested', 'qualified'];
        $warmStatuses = ['follow_up', 'interested', 'qualified'];

        $openLeadsCount = $leads->filter(fn (Lead $l) => ! in_array($l->status, ['converted', 'won', 'lost'], true))->count();
        $hotLeadsCount = $leads->filter(fn (Lead $l) => in_array($l->status, $hotStatuses, true))->count();
        $wonOverall = $leads->filter(fn (Lead $l) => in_array($l->status, $wonStatuses, true))->count();
        $wonThisMonth = $leads->filter(fn (Lead $l) => in_array($l->status, $wonStatuses, true) && $l->updated_at && $l->updated_at->gte($monthStart))->count();

        $callsTodayTotal = $weekActivities->filter(fn ($a) => $a->created_at && $a->created_at->betweenIncluded($todayStart, $todayEnd))->count()
            + $completedFollowupsToday->count();

        // Per-rep cards
        $teamCards = [];
        foreach ($teamUsers as $rep) {
            $repLeads = $leads->filter(fn (Lead $l) => (int) $l->assigned_to === (int) $rep->id);
            $repLeadIds = $repLeads->pluck('id')->all();

            $repTotal = $repLeads->count();
            $repWonTotal = $repLeads->filter(fn (Lead $l) => in_array($l->status, $wonStatuses, true))->count();
            $repWonMonth = $repLeads->filter(fn (Lead $l) => in_array($l->status, $wonStatuses, true) && $l->updated_at && $l->updated_at->gte($monthStart))->count();
            $repWarm = $repLeads->filter(fn (Lead $l) => in_array($l->status, $warmStatuses, true))->count();
            $repDead = $repLeads->filter(fn (Lead $l) => $l->status === 'lost')->count();
            $repOpen = max(0, $repTotal - $repWonTotal - $repDead);
            $repHot = $repLeads->filter(fn (Lead $l) => in_array($l->status, $hotStatuses, true))->count();

            $repNeverCalled = $repLeads->filter(fn (Lead $l) => $l->status === 'new' && (int) $l->activities_count <= 1)->count();
            $repWithoutNotes = $repLeads->filter(fn (Lead $l) => ! in_array($l->status, ['converted', 'won', 'lost'], true) && (int) $l->notes_count === 0)->count();

            $repOverdue = $overdueFollowups->filter(fn (LeadFollowup $f) => in_array($f->lead_id, $repLeadIds, true) || (int) $f->user_id === (int) $rep->id);
            $repMissedCount = $repOverdue->count();

            $repWeekActs = $weekActivities->filter(fn ($a) => (int) $a->user_id === (int) $rep->id);
            $repCallsWeek = $repWeekActs->count();
            $repCallsToday = $repWeekActs->filter(fn ($a) => $a->created_at && $a->created_at->betweenIncluded($todayStart, $todayEnd))->count()
                + $completedFollowupsToday->filter(fn ($f) => (int) $f->user_id === (int) $rep->id)->count();

            $distinctLeadSheets = $repLeads->pluck('lead_sheet_id')->filter()->unique()->count();
            $sheetsCount = max((int) ($sheetCountsByUser[$rep->id] ?? 0), $distinctLeadSheets);

            $lastAtRaw = $latestActivityByUser[$rep->id] ?? null;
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

        // Sort busiest / highest leads first
        usort($teamCards, fn (array $a, array $b) => ($b['total_leads'] <=> $a['total_leads']) ?: strcasecmp($a['name'], $b['name']));

        // Smart live suggestions (rule-based from real CRM metrics)
        $suggestions = $this->buildSmartSuggestions($teamCards, $overdueFollowups->count());

        // Needs action now (overdue follow-ups first, then due today)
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

    private function formatSheetCard(LeadSheet $sheet, $leads, User $user): array
    {
        $stats = $this->computeSheetStats($leads);

        // Combine explicit sheet assignees + users assigned to leads inside this sheet
        $assigneeMap = [];
        foreach ($sheet->assignees as $member) {
            $assigneeMap[$member->id] = [
                'id' => $member->id,
                'name' => $member->name,
                'avatar_url' => $member->avatar_url,
            ];
        }
        foreach ($leads as $lead) {
            if ($lead->assignedUser && ! isset($assigneeMap[$lead->assignedUser->id])) {
                $assigneeMap[$lead->assignedUser->id] = [
                    'id' => $lead->assignedUser->id,
                    'name' => $lead->assignedUser->name,
                    'avatar_url' => $lead->assignedUser->avatar_url,
                ];
            }
        }

        $latestLeadUpdate = $leads->max('updated_at');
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

    private function formatVirtualUnassignedCard($leads): array
    {
        $stats = $this->computeSheetStats($leads);
        $assigneeMap = [];
        foreach ($leads as $lead) {
            if ($lead->assignedUser && ! isset($assigneeMap[$lead->assignedUser->id])) {
                $assigneeMap[$lead->assignedUser->id] = [
                    'id' => $lead->assignedUser->id,
                    'name' => $lead->assignedUser->name,
                    'avatar_url' => $lead->assignedUser->avatar_url,
                ];
            }
        }

        $latestUpdate = $leads->max('updated_at');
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

    private function computeSheetStats($leads): array
    {
        $total = $leads->count();
        $won = $leads->filter(fn (Lead $l) => in_array($l->status, ['converted', 'won'], true))->count();
        $lost = $leads->filter(fn (Lead $l) => $l->status === 'lost')->count();
        $open = max(0, $total - $won - $lost);

        $counts = $leads->groupBy('status')->map->count();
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

        // 1. Top winner + uncalled opportunity
        $byWins = $teamCards;
        usort($byWins, fn ($a, $b) => $b['won_total'] <=> $a['won_total']);
        $top = $byWins[0];
        $topFirst = strtok($top['name'], ' ') ?: $top['name'];
        if ($top['won_total'] > 0 && $top['never_called'] > 0) {
            $insights[] = "{$topFirst} leads with {$top['won_total']} ".($top['won_total'] === 1 ? 'win' : 'wins')." but has {$top['never_called']} leads never called — needs action.";
        } elseif ($top['won_total'] > 0) {
            $insights[] = "{$topFirst} leads the team with {$top['won_total']} converted ".($top['won_total'] === 1 ? 'lead' : 'leads')." ({$top['conversion_rate']}% conversion).";
        }

        // 2. Reps with overdue follow-ups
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

        // 3. Action summary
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
}
