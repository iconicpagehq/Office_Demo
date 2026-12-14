<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreLeadRequest;
use App\Http\Requests\UpdateLeadRequest;
use App\Http\Resources\LeadResource;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LeadController extends BaseApiController
{
    /**
     * Log activity for a lead.
     */
    private function logActivity(Lead $lead, string $activityType, string $description, ?string $oldValue = null, ?string $newValue = null)
    {
        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => Auth::id(),
            'activity_type' => $activityType,
            'description' => $description,
            'old_value' => $oldValue,
            'new_value' => $newValue,
        ]);
    }

    /**
     * Build the filtered & scoped Lead query shared by index() and ids().
     */
    private function buildFilteredQuery(Request $request, \App\Services\MarketingAudienceResolver $resolver)
    {
        $user = $request->user();

        $audience = ['filters' => array_filter([
            'search' => $request->query('search'),
            'status' => $request->query('status'),
            'source' => $request->query('source'),
            'assigned_to' => $request->query('assigned_to'),
        ], static fn ($value) => $value !== null && $value !== '')];

        $unusableSegment = false;

        if ($request->filled('segment')) {
            $segment = \App\Models\LeadSegment::query()
                ->visibleTo($user)
                ->find((int) $request->integer('segment'));

            if ($segment === null) {
                $unusableSegment = true;
            } else {
                $audience['segment_ids'] = [$segment->id];
            }
        }

        $query = $resolver->query($audience, $user);

        if ($request->filled('sheet_id')) {
            $sheetId = (string) $request->query('sheet_id');
            if ($sheetId === 'unassigned') {
                $query->whereNull('leads.lead_sheet_id');
            } elseif (ctype_digit($sheetId)) {
                $query->where('leads.lead_sheet_id', (int) $sheetId);
            }
        }

        if ($request->filled('date')) {
            $date = (string) $request->query('date');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $query->whereDate('leads.created_at', $date);
            }
        }

        $quick = (string) $request->query('quick', '');
        if ($quick === 'hot') {
            $query->whereIn('leads.status', ['interested', 'qualified']);
        } elseif ($quick === 'this_month') {
            $query->where('leads.created_at', '>=', now()->startOfMonth());
        }

        if ($unusableSegment) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, \App\Services\MarketingAudienceResolver $resolver)
    {
        $this->authorize('viewAny', Lead::class);

        $perPage = min(100, max(1, (int) $request->integer('per_page', 15)));

        $query = $this->buildFilteredQuery($request, $resolver)
            ->with(['creator', 'assignedUser', 'sheet', 'pendingFollowups'])
            ->withCount([
                'notes',
                'activities as calls_count' => fn ($q) => $q->where('activity_type', 'call'),
                'pendingFollowups as pending_followups_count',
                'followups as overdue_followups_count' => fn ($q) => $q->where('status', 'pending')->where('followup_date', '<', now()),
            ]);

        $leads = $query->latest()->paginate($perPage)->withQueryString();

        // Latest call outcomes per lead (oldest -> newest, max 3) so the sheet
        // can colour the attempt circles with the outcome that was logged.
        $callOutcomes = LeadActivity::query()
            ->whereIn('lead_id', $leads->getCollection()->pluck('id'))
            ->where('activity_type', 'call')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'lead_id', 'new_value'])
            ->groupBy('lead_id')
            ->map(fn ($items) => $items->take(3)->pluck('new_value')->reverse()->values()->all());

        foreach ($leads as $lead) {
            $lead->setAttribute('call_outcomes', $callOutcomes->get($lead->id, []));
        }

        return $this->sendResponse(
            LeadResource::collection($leads)->response()->getData(true),
            'Leads retrieved successfully.'
        );
    }

    /**
     * Options for the "Push to client" modal (existing active clients + assignable project staff).
     */
    public function pushOptions(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();

        $customers = Customer::query()
            ->forUser($user)
            ->where('status', 'active')
            ->orderByRaw('COALESCE(NULLIF(company, ""), name)')
            ->get(['id', 'name', 'company', 'email', 'phone']);

        $staff = \App\Models\User::active()
            ->whereDoesntHave('roles', fn ($r) => $r->where('name', \App\Rbac\Rbac::CLIENT_REPORTING_ROLE))
            ->orderBy('name')
            ->get(['id', 'name', 'department', 'designation']);

        $services = \App\Models\Service::active()
            ->orderBy('name')
            ->get()
            ->map(fn ($service) => [
                'id' => $service->id,
                'name' => $service->name,
                'rate' => (float) $service->rate,
                'frequency_label' => $service->frequency_label,
            ])
            ->values();

        return $this->sendResponse([
            'customers' => $customers,
            'staff' => $staff,
            'services' => $services,
        ], 'Push options loaded.');
    }

    /**
     * Return all lead IDs matching the current filters/sheet/scope across every page.
     */
    public function ids(Request $request, \App\Services\MarketingAudienceResolver $resolver)
    {
        $this->authorize('viewAny', Lead::class);

        $ids = $this->buildFilteredQuery($request, $resolver)
            ->latest()
            ->pluck('leads.id')
            ->map(static fn ($id) => (int) $id)
            ->values()
            ->all();

        return $this->sendResponse([
            'ids' => $ids,
            'total' => count($ids),
        ], 'Lead IDs retrieved successfully.');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreLeadRequest $request)
    {
        $this->authorize('create', Lead::class);
        $user = $request->user();
        $data = $request->validated();
        $hierarchy = app(\App\Services\LeadHierarchyService::class);

        if (! $user->isAdmin() && ! $user->isManager()) {
            // Employee-added leads auto-assign to the employee (visible to Employee, their Manager, and Admin)
            $data['assigned_to'] = $user->id;
        } elseif (! empty($data['assigned_to'])) {
            $target = \App\Models\User::find($data['assigned_to']);
            if (! $target || ! $hierarchy->canAssignTarget($user, $target, allowManagerSelf: true)) {
                return $this->sendError($hierarchy->hierarchyRejectionMessage($user), [
                    'assigned_to' => [$hierarchy->hierarchyRejectionMessage($user)],
                ], 422);
            }
        } elseif (! $user->isAdmin()) {
            // Manager-added lead with no assignee defaults to Manager's queue (ready to distribute to Employees)
            $data['assigned_to'] = $user->id;
        }

        $lead = Lead::create([
            ...$data,
            'created_by' => $user->id,
        ]);

        $this->logActivity($lead, 'created', 'Lead created');

        if ($lead->assigned_to) {
            $assignee = \App\Models\User::find($lead->assigned_to);
            if ($assignee) {
                $this->logActivity($lead, 'assigned', "Assigned to {$assignee->name}");
            }
        }

        $lead->load(['creator', 'assignedUser', 'sheet']);

        return $this->sendResponse(new LeadResource($lead), 'Lead created successfully.', 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Lead $lead)
    {
        $this->authorize('view', $lead);
        $lead->load([
            'creator',
            'assignedUser',
            'pendingFollowups',
            'activities.user',
            'followups.user',
            'convertedCustomer',
            'notes.user',
            'statusLogs.changer',
        ]);

        return $this->sendResponse(new LeadResource($lead), 'Lead retrieved successfully.');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateLeadRequest $request, Lead $lead)
    {
        $this->authorize('update', $lead);
        $user = $request->user();
        $data = $request->validated();
        $hierarchy = app(\App\Services\LeadHierarchyService::class);

        if (array_key_exists('assigned_to', $data) && (int) ($data['assigned_to'] ?? 0) !== (int) ($lead->assigned_to ?? 0)) {
            if (! $user->isAdmin() && ! $user->isManager()) {
                unset($data['assigned_to']);
            } elseif (! empty($data['assigned_to'])) {
                $target = \App\Models\User::find($data['assigned_to']);
                if (! $target || ! $hierarchy->canAssignTarget($user, $target, allowManagerSelf: true)) {
                    return $this->sendError($hierarchy->hierarchyRejectionMessage($user), [
                        'assigned_to' => [$hierarchy->hierarchyRejectionMessage($user)],
                    ], 422);
                }
            }
        }

        $changes = [];
        $nextStatus = $data['status'] ?? null;
        $shouldAutoConvert = $nextStatus !== null
            && in_array($nextStatus, ['won', 'converted'], true)
            && ! $lead->isConverted();

        if ($shouldAutoConvert && ! $user->can('convert', $lead)) {
            return $this->sendError('You do not have permission to convert leads to customers.', [], 403);
        }

        if ($nextStatus !== null && $nextStatus !== $lead->status && ! $shouldAutoConvert) {
            $changes['status'] = ['old' => $lead->status, 'new' => $nextStatus];
        }

        if ($shouldAutoConvert) {
            unset($data['status']);
        }

        $lead->update($data);

        if ($shouldAutoConvert) {
            $lead->convertOrLinkCustomer($user->id, $nextStatus);
        } elseif (isset($changes['status'])) {
            $change = $changes['status'];
            $this->logActivity(
                $lead,
                'status_changed',
                "Status changed from {$change['old']} to {$change['new']}",
                $change['old'],
                $change['new']
            );
        }

        if (empty($changes) && ! $shouldAutoConvert) {
            $this->logActivity($lead, 'updated', 'Lead information updated');
        }

        return $this->sendResponse(new LeadResource($lead->fresh()), 'Lead updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Lead $lead)
    {
        $this->authorize('delete', $lead);
        $leadName = $lead->name;
        $lead->delete();

        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => Auth::id(),
            'activity_type' => 'deleted',
            'description' => "Lead '{$leadName}' moved to trash",
            'old_value' => null,
            'new_value' => null,
        ]);

        return $this->sendResponse([], 'Lead deleted successfully.');
    }

    /**
     * Display trashed leads
     */
    public function trash(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $query = Lead::onlyTrashed()->with('creator');

        // Data scope also applies to the trash listing.
        $query->applyDataScope($request->user(), 'leads');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%");
            });
        }

        $leads = $query->latest('deleted_at')->paginate(15);

        return $this->sendResponse(
            LeadResource::collection($leads)->response()->getData(true),
            'Trashed leads retrieved successfully.'
        );
    }

    /**
     * Restore a trashed lead
     */
    public function restore($id)
    {
        $lead = Lead::onlyTrashed()->find($id);
        if (!$lead) {
            return $this->sendError('Lead not found in trash.');
        }

        $this->authorize('update', $lead);

        $lead->restore();

        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => Auth::id(),
            'activity_type' => 'restored',
            'description' => "Lead '{$lead->name}' restored from trash",
            'old_value' => null,
            'new_value' => null,
        ]);

        return $this->sendResponse(new LeadResource($lead), 'Lead restored successfully.');
    }

    /**
     * Permanently delete a lead
     */
    public function forceDelete($id)
    {
        $lead = Lead::onlyTrashed()->find($id);
        if (!$lead) {
            return $this->sendError('Lead not found in trash.');
        }

        $this->authorize('delete', $lead);

        $leadName = $lead->name;
        $lead->forceDelete();

        return $this->sendResponse([], "Lead '{$leadName}' permanently deleted.");
    }

    /**
     * Convert lead to customer
     */
    public function convertToCustomer(Request $request, $id)
    {
        $lead = Lead::find($id);
        if (!$lead) {
            return $this->sendError('Lead not found.');
        }

        $this->authorize('convert', $lead);

        $user = Auth::user();

        if ($lead->isConverted()) {
            return $this->sendError('Lead is already converted to a customer.', [], 400);
        }

        if ($request->boolean('push_to_client') || $request->filled('project_name')) {
            $pushData = $request->validate([
                'client_mode' => 'required|in:new,existing',
                'existing_customer_id' => 'required_if:client_mode,existing|nullable|integer|exists:customers,id',
                'client_name' => 'required_if:client_mode,new|nullable|string|max:255',
                'contact_person' => 'nullable|string|max:255',
                'mobile' => 'nullable|string|max:60',
                'email' => 'nullable|email|max:255',
                'project_name' => 'required|string|max:150',
                'project_description' => 'required|string|max:5000',
                'deal_value' => 'required|numeric|min:0|max:999999999',
                'payment_booked_now' => 'nullable|numeric|min:0|max:999999999',
                'start_date' => 'nullable|date',
                'delivery_date' => 'nullable|date',
                'project_lead_id' => 'nullable|integer|exists:users,id',
                'team_member_ids' => 'nullable|array',
                'team_member_ids.*' => 'integer|exists:users,id',
                'service_ids' => 'nullable|array',
                'service_ids.*' => 'integer|exists:services,id',
                'other_service_name' => 'nullable|string|max:255',
                'other_service_amount' => 'nullable|numeric|min:0|max:999999999',
            ]);

            $result = $lead->pushToClientAndProject($user->id, $pushData, 'converted');

            return $this->sendResponse([
                'lead' => new LeadResource($lead->fresh()),
                'customer_id' => $result['customer']->id,
                'project_id' => $result['project']->id,
                'invoice_id' => $result['invoice']?->id,
                'invoice_number' => $result['invoice']?->invoice_number,
                'customer_created' => $result['customer_created'],
            ], $result['customer_created']
                ? 'Client, project, and invoice created!'
                : 'Linked to existing client; project and invoice created!');
        }

        $conversion = $lead->convertOrLinkCustomer($user->id, 'converted');
        $customer = $conversion['customer'];

        return $this->sendResponse([
            'lead' => new LeadResource($lead->fresh()),
            'customer_id' => $customer->id,
            'customer_created' => $conversion['created'],
        ], $conversion['created']
            ? 'Lead converted to customer successfully.'
            : 'Lead linked to existing customer successfully.');
    }

    /**
     * Display leads dashboard with statistics.
     */
    public function dashboard(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();

        $baseQuery = Lead::query();

        // KPI scope. No-op for the admin.
        $baseQuery->applyDataScope($user, 'leads');

        $totalLeads = (clone $baseQuery)->count();
        $newLeads = (clone $baseQuery)->where('status', 'new')->count();
        $contactedLeads = (clone $baseQuery)->where('status', 'contacted')->count();
        $interestedLeads = (clone $baseQuery)->where('status', 'interested')->count();
        $qualifiedLeads = (clone $baseQuery)->where('status', 'qualified')->count();
        $convertedLeads = (clone $baseQuery)->where('status', 'converted')->count();
        $lostLeads = (clone $baseQuery)->where('status', 'lost')->count();

        $leadsBySource = (clone $baseQuery)
            ->select('source', DB::raw('count(*) as count'))
            ->whereNotNull('source')
            ->groupBy('source')
            ->get()
            ->pluck('count', 'source');

        $recentLeads = (clone $baseQuery)
            ->where('created_at', '>=', now()->subDays(7))
            ->count();

        $followupQuery = LeadFollowup::where('status', 'pending');
        $followupQuery->applyDataScope($user, 'followups');
        $pendingFollowups = $followupQuery->count();
        $overdueFollowups = (clone $followupQuery)->where('followup_date', '<', now())->count();

        $stats = [
            'total_leads' => $totalLeads,
            'status_counts' => [
                'new' => $newLeads,
                'contacted' => $contactedLeads,
                'interested' => $interestedLeads,
                'qualified' => $qualifiedLeads,
                'converted' => $convertedLeads,
                'lost' => $lostLeads,
            ],
            'recent_leads_count' => $recentLeads,
            'leads_by_source' => $leadsBySource,
            'pending_followups' => $pendingFollowups,
            'overdue_followups' => $overdueFollowups,
        ];

        return $this->sendResponse($stats, 'Lead statistics retrieved successfully.');
    }
}
