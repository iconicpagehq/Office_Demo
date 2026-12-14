<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLeadRequest;
use App\Http\Requests\UpdateLeadRequest;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Imports\LeadsImport;
use App\Exports\LeadsExportTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class LeadController extends Controller
{
    /**
     * Log activity for a lead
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
     * Display a listing of the resource.
     */
    public function index(Request $request, \App\Services\MarketingAudienceResolver $resolver)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();

        $segments = $user->can('lead_segments.view')
            ? \App\Models\LeadSegment::query()->visibleTo($user)->orderBy('name')->get(['id', 'name', 'is_shared'])
            : collect();

        // One grammar for the list and for the mail (D18). The ad-hoc filters the
        // panel collects and the saved segment go through the audience resolver,
        // so the rows on this page and the recipients a send freezes are decided
        // by the same code — "select all → Email" cannot mail a different set
        // than the one being looked at.
        $audience = ['filters' => array_filter([
            'search' => $request->query('search'),
            'status' => $request->query('status'),
            'source' => $request->query('source'),
            'assigned_to' => $request->query('assigned_to'),
        ], static fn ($value) => $value !== null && $value !== '')];

        if ($request->filled('segment')) {
            $segment = $segments->firstWhere('id', (int) $request->integer('segment'));

            if ($segment === null) {
                // A hand-edited link to a segment this person cannot see must not
                // fall back to the whole list.
                $unusableSegment = true;
            } else {
                $audience['segment_ids'] = [$segment->id];
            }
        }

        $query = $resolver->query($audience, $user)
            ->with(['creator', 'assignedUser', 'pendingFollowups'])
            ->latest();

        if ($unusableSegment ?? false) {
            $query->whereRaw('1 = 0');
        }

        $leads = $query->paginate(15)->withQueryString();

        // Assignable hierarchy targets (Admin => Managers; Manager => Employees)
        $assignableUsers = app(\App\Services\LeadHierarchyService::class)->distributableUsers($user);

        return view('leads.index', compact('leads', 'assignableUsers', 'segments'));
    }

    /**
     * Show Manual vs Bulk Import choice.
     */
    public function create()
    {
        $this->authorize('create', Lead::class);

        return view('leads.create-options');
    }

    /**
     * Show manual creation form
     */
    public function createManual()
    {
        $this->authorize('create', Lead::class);
        $user = Auth::user();

        $assignableUsers = app(\App\Services\LeadHierarchyService::class)->distributableUsers($user);

        return view('leads.create', compact('assignableUsers'));
    }

    /**
     * Show bulk import form
     */
    public function createBulk()
    {
        $this->authorize('import', Lead::class);

        return view('leads.bulk-import');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreLeadRequest $request)
    {
        $this->authorize('create', Lead::class);

        $data = $request->validated();
        $user = Auth::user();
        $hierarchy = app(\App\Services\LeadHierarchyService::class);

        if (! $user->isAdmin() && ! $user->isManager()) {
            // Employee-created leads auto-assign to the employee (visible to Employee, their Manager, and Admin)
            $data['assigned_to'] = $user->id;
        } elseif (! empty($data['assigned_to'])) {
            $target = \App\Models\User::find($data['assigned_to']);
            if (! $target || ! $hierarchy->canAssignTarget($user, $target, allowManagerSelf: true)) {
                return back()->withErrors(['assigned_to' => $hierarchy->hierarchyRejectionMessage($user)])->withInput();
            }
        } elseif (! $user->isAdmin()) {
            // Manager didn't specify assigned_to -> lands in manager's own queue ready to distribute
            $data['assigned_to'] = $user->id;
        }

        $lead = Lead::create([
            ...$data,
            'created_by' => $user->id,
        ]);

        $this->logActivity($lead, 'created', 'Lead created manually');

        if ($lead->assigned_to) {
            $assignee = \App\Models\User::find($lead->assigned_to);
            if ($assignee) {
                $this->logActivity($lead, 'assigned', "Assigned to {$assignee->name}");
            }
        }

        return redirect()->route('leads.index')
            ->with('success', 'Lead created successfully.');
    }

    /**
     * Store bulk imported leads
     */
    public function bulkImportStore(Request $request)
    {
        $this->authorize('import', Lead::class);

        $rawSheetId = $request->input('lead_sheet_id');
        if ($rawSheetId === null || $rawSheetId === '') {
            $rawSheetId = $request->query('lead_sheet_id');
        }
        if ($rawSheetId === 'unassigned' || $rawSheetId === '' || $rawSheetId === 'null') {
            $rawSheetId = null;
        }
        $request->merge(['lead_sheet_id' => $rawSheetId]);

        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv,txt|max:25600',
            'lead_sheet_id' => 'nullable|integer|exists:lead_sheets,id',
        ]);

        @set_time_limit(180);

        $sheetId = $request->filled('lead_sheet_id') ? (int) $request->input('lead_sheet_id') : null;
        $sheet = $sheetId ? \App\Models\LeadSheet::find($sheetId) : null;

        try {
            $uploadedFile = $request->file('file');
            $ext = strtolower((string) $uploadedFile->getClientOriginalExtension());
            $readerType = in_array($ext, ['csv', 'txt'], true) ? \Maatwebsite\Excel\Excel::CSV : null;

            $import = new LeadsImport($sheetId);
            Excel::import($import, $uploadedFile, null, $readerType);

            $summary = [
                'success' => $import->getSuccessCount(),
                'duplicates' => $import->getDuplicateCount(),
                'skipped' => $import->getSkippedCount(),
            ];
            $importErrors = $import->getErrors();

            if ($sheet && $summary['success'] > 0) {
                $sheet->touch();
            }

            $isError = false;
            if ($summary['success'] > 0) {
                $targetLabel = $sheet ? " into \"{$sheet->name}\"" : '';
                $message = $summary['success'] . " lead(s) imported successfully{$targetLabel}.";
                if ($summary['duplicates'] > 0) {
                    $message .= ' ' . $summary['duplicates'] . ' already existed and were skipped.';
                }
            } elseif ($summary['duplicates'] > 0) {
                $message = 'No new leads imported — ' . $summary['duplicates'] . ' already exist in CRM.';
            } elseif ($summary['skipped'] > 0) {
                $isError = true;
                $message = 'No leads were imported. Please fix the errors and try again.';
            } else {
                $isError = true;
                $message = 'No valid rows found in the file.';
            }

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => ! $isError,
                    'message' => $message,
                    'data' => [
                        'summary' => $summary,
                        'errors' => $importErrors,
                        'lead_sheet_id' => $sheetId,
                        'sheet_name' => $sheet?->name,
                    ],
                ], $isError ? 422 : 200);
            }

            $redirect = redirect()->route('leads.create.bulk')
                ->with('import_summary', $summary);

            if (! empty($importErrors)) {
                $redirect->with('import_errors', $importErrors);
            }

            return $redirect->with($isError ? 'error' : 'success', $message);
        } catch (\Throwable $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error importing leads: ' . $e->getMessage(),
                ], 422);
            }

            return back()->with('error', 'Error importing leads: ' . $e->getMessage());
        }
    }

    /**
     * Download bulk import template
     */
    public function downloadTemplate()
    {
        $this->authorize('import', Lead::class);

        return Excel::download(new LeadsExportTemplate(), 'leads_import_template.xlsx');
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
            'activities.user',
            'statusLogs.changer',
            'followups.user',
            'convertedCustomer',
            'notes.user',
        ]);

        $user = Auth::user();

        // The Emails tab is what a salesperson checks before deciding a lead
        // still needs chasing, so it loads with the lead rather than on click.
        if ($user->can('email_marketing.view')) {
            $lead->load(['marketingRecipients.template', 'marketingRecipients.campaign.creator']);
        }

        $emailTemplates = $user->can('email_marketing.send')
            ? \App\Models\MarketingTemplate::query()->active()->orderBy('name')->get(['id', 'name'])
            : collect();

        $assignableUsers = app(\App\Services\LeadHierarchyService::class)->distributableUsers($user);

        return view('leads.show', compact('lead', 'assignableUsers', 'emailTemplates'));
    }

    /**
     * Quick status update endpoint
     */
    public function updateStatus(Request $request, Lead $lead)
    {
        $this->authorize('updateStatus', $lead);

        $request->validate([
            'status' => 'required|string|in:new,contacted,follow_up,interested,qualified,converted,won,lost',
            'notes' => 'nullable|string|max:1000',
        ]);

        $user = $request->user();
        $nextStatus = (string) $request->status;
        $customerId = $lead->converted_to_customer_id;
        $customerCreated = false;
        $message = 'Lead status updated to ' . ucfirst(str_replace('_', ' ', $nextStatus));

        if (in_array($nextStatus, ['won', 'converted'], true) && ! $lead->isConverted()) {
            if (! $user->can('convert', $lead)) {
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You do not have permission to convert leads to customers.',
                    ], 403);
                }

                abort(403, 'You do not have permission to convert leads to customers.');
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

                $result = $lead->pushToClientAndProject($user->id, $pushData, $nextStatus);
                $customerId = $result['customer']->id;
                $projectId = $result['project']->id;
                $invoice = $result['invoice'] ?? null;
                $customerCreated = $result['customer_created'];
                $message = $customerCreated
                    ? 'Client, project, and invoice created!'
                    : 'Linked to existing client; project and invoice created!';

                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'message' => $message,
                        'status' => $nextStatus,
                        'customer_id' => $customerId,
                        'project_id' => $projectId,
                        'invoice_id' => $invoice?->id,
                        'invoice_number' => $invoice?->invoice_number,
                        'customer_created' => $customerCreated,
                        'lead' => $lead->fresh(),
                    ]);
                }

                return back()->with('success', $message);
            }

            $conversion = $lead->convertOrLinkCustomer($user->id, $nextStatus);
            $customerId = $conversion['customer']->id;
            $customerCreated = $conversion['created'];
            $label = $nextStatus === 'won' ? 'Won / Closed' : 'Converted';
            $message = $customerCreated
                ? "Lead marked as {$label} and added to Customers."
                : "Lead marked as {$label} and linked to existing customer.";
        } else {
            $lead->recordStatusChange($nextStatus, $user->id, $request->notes);
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'status' => $nextStatus,
                'customer_id' => $customerId,
                'customer_created' => $customerCreated,
                'lead' => $lead->fresh(),
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Assign / reassign a lead to a team member
     */
    public function reassign(Request $request, Lead $lead)
    {
        $this->authorize('reassign', $lead);
        $actor = $request->user();
        $hierarchy = app(\App\Services\LeadHierarchyService::class);

        $request->validate([
            'assigned_to' => 'required|exists:users,id',
            'notes' => 'nullable|string|max:500',
        ]);

        $newAssignee = \App\Models\User::findOrFail($request->assigned_to);
        if (! $hierarchy->canAssignTarget($actor, $newAssignee, allowManagerSelf: true)) {
            $err = $hierarchy->hierarchyRejectionMessage($actor);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $err], 422);
            }

            return back()->with('error', $err);
        }

        $oldAssignee = $lead->assignedUser;

        $lead->update(['assigned_to' => $newAssignee->id]);

        $tierLabel = $actor->isAdmin() ? 'Manager' : 'Employee';
        $desc = "Lead assigned to {$tierLabel} {$newAssignee->name}" . ($oldAssignee ? " (previously: {$oldAssignee->name})" : "");
        if ($request->notes) {
            $desc .= " - {$request->notes}";
        }

        $this->logActivity($lead, 'assigned', $desc, $oldAssignee?->id, (string) $newAssignee->id);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Lead assigned to {$newAssignee->name}.",
                'assigned_user' => $newAssignee,
            ]);
        }

        return back()->with('success', "Lead assigned to {$newAssignee->name}.");
    }

    /**
     * Bulk reassign leads
     */
    public function bulkReassign(Request $request)
    {
        $this->authorize('reassign', Lead::class);
        $actor = $request->user();
        $hierarchy = app(\App\Services\LeadHierarchyService::class);

        $request->validate([
            'lead_ids' => 'required|array|min:1',
            'lead_ids.*' => 'required|integer',
            'assigned_to' => 'required|exists:users,id',
        ]);

        $newAssignee = \App\Models\User::findOrFail($request->assigned_to);
        if (! $hierarchy->canAssignTarget($actor, $newAssignee, allowManagerSelf: true)) {
            $err = $hierarchy->hierarchyRejectionMessage($actor);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $err], 422);
            }

            return redirect()->route('leads.index')->with('error', $err);
        }

        @set_time_limit(120);

        $requestedLeadIds = array_values(array_unique(array_map('intval', $request->lead_ids)));
        $matchedLeads = [];
        foreach (array_chunk($requestedLeadIds, 900) as $idChunk) {
            $rows = Lead::query()
                ->applyDataScope($actor, 'leads')
                ->whereIn('id', $idChunk)
                ->get(['id', 'assigned_to']);
            foreach ($rows as $row) {
                $matchedLeads[] = [
                    'id' => (int) $row->id,
                    'old_assigned_to' => $row->assigned_to ? (string) $row->assigned_to : null,
                ];
            }
        }

        $matchedCount = count($matchedLeads);
        $tierLabel = $actor->isAdmin() ? 'Manager' : 'Employee';
        $now = now()->format('Y-m-d H:i:s');
        $actorId = $actor->id;

        if ($matchedCount > 0) {
            $matchedIds = array_column($matchedLeads, 'id');
            DB::transaction(function () use ($matchedIds, $matchedLeads, $newAssignee, $tierLabel, $now, $actorId) {
                foreach (array_chunk($matchedIds, 900) as $chunk) {
                    Lead::whereIn('id', $chunk)->update([
                        'assigned_to' => $newAssignee->id,
                        'updated_at' => $now,
                    ]);
                }

                $desc = "Bulk reassigned to {$tierLabel} {$newAssignee->name}";
                $activityRows = [];
                foreach ($matchedLeads as $item) {
                    $activityRows[] = [
                        'lead_id' => $item['id'],
                        'user_id' => $actorId,
                        'activity_type' => 'assigned',
                        'description' => $desc,
                        'old_value' => $item['old_assigned_to'],
                        'new_value' => (string) $newAssignee->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                foreach (array_chunk($activityRows, 500) as $actBatch) {
                    DB::table('lead_activities')->insert($actBatch);
                }
            });
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "{$matchedCount} lead(s) successfully reassigned to {$newAssignee->name}.",
                'count' => $matchedCount,
                'assigned_user' => $newAssignee,
            ]);
        }

        return redirect()->route('leads.index')->with('success', "{$matchedCount} lead(s) successfully reassigned to {$newAssignee->name}.");
    }

    /**
     * Bulk distribute leads evenly (Round-Robin) among selected employees
     */
    public function bulkDistribute(Request $request)
    {
        $this->authorize('reassign', Lead::class);
        $actor = $request->user();
        $hierarchy = app(\App\Services\LeadHierarchyService::class);

        $request->validate([
            'lead_ids' => 'required|array|min:1',
            'lead_ids.*' => 'required|integer',
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'required|exists:users,id',
        ]);

        $allowedIds = $hierarchy->distributableUsers($actor)->pluck('id')->all();
        $requestedIds = array_map('intval', $request->user_ids);
        $invalidIds = array_diff($requestedIds, $allowedIds);

        if (! empty($invalidIds)) {
            $err = $hierarchy->hierarchyRejectionMessage($actor);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $err], 422);
            }

            return redirect()->route('leads.index')->with('error', $err);
        }

        $users = \App\Models\User::whereIn('id', $requestedIds)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->values();

        if ($users->isEmpty()) {
            $tierPlural = $actor->isAdmin() ? 'Managers' : 'Employees';
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => "Please select at least one active {$tierPlural} to distribute leads.",
                ], 422);
            }

            return redirect()->route('leads.index')->with('error', "Please select at least one active {$tierPlural} to distribute leads.");
        }

        @set_time_limit(120);

        $requestedLeadIds = array_values(array_unique(array_map('intval', $request->lead_ids)));
        $matchedLeads = [];
        foreach (array_chunk($requestedLeadIds, 900) as $idChunk) {
            $rows = Lead::query()
                ->applyDataScope($actor, 'leads')
                ->whereIn('id', $idChunk)
                ->orderBy('id')
                ->get(['id', 'assigned_to']);
            foreach ($rows as $row) {
                $matchedLeads[] = [
                    'id' => (int) $row->id,
                    'old_assigned_to' => $row->assigned_to ? (string) $row->assigned_to : null,
                ];
            }
        }

        $matchedCount = count($matchedLeads);
        $userCount = $users->count();
        $tierLabel = $actor->isAdmin() ? 'Manager' : 'Employee';
        $now = now()->format('Y-m-d H:i:s');
        $actorId = $actor->id;

        if ($matchedCount > 0) {
            $buckets = [];
            $activityRows = [];

            foreach ($matchedLeads as $index => $item) {
                $assignee = $users[$index % $userCount];
                $buckets[$assignee->id][] = $item['id'];
                $activityRows[] = [
                    'lead_id' => $item['id'],
                    'user_id' => $actorId,
                    'activity_type' => 'assigned',
                    'description' => "Auto-distributed (Round-Robin) to {$tierLabel} {$assignee->name}",
                    'old_value' => $item['old_assigned_to'],
                    'new_value' => (string) $assignee->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::transaction(function () use ($buckets, $activityRows, $now) {
                foreach ($buckets as $assigneeId => $idsForAssignee) {
                    foreach (array_chunk($idsForAssignee, 900) as $chunk) {
                        Lead::whereIn('id', $chunk)->update([
                            'assigned_to' => $assigneeId,
                            'updated_at' => $now,
                        ]);
                    }
                }

                foreach (array_chunk($activityRows, 500) as $actBatch) {
                    DB::table('lead_activities')->insert($actBatch);
                }
            });
        }

        $names = $users->pluck('name')->join(', ', ' and ');
        $tierPlural = $actor->isAdmin() ? 'manager(s)' : 'employee(s)';
        $message = "Successfully distributed {$matchedCount} lead(s) evenly among {$userCount} {$tierPlural} ({$names}).";

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'count' => $matchedCount,
            ]);
        }

        return redirect()->route('leads.index')->with('success', $message);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Lead $lead)
    {
        $this->authorize('update', $lead);

        $user = Auth::user();
        $assignableUsers = app(\App\Services\LeadHierarchyService::class)->distributableUsers($user);

        return view('leads.edit', compact('lead', 'assignableUsers'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateLeadRequest $request, Lead $lead)
    {
        $this->authorize('update', $lead);

        $data = $request->validated();

        $changes = [];

        if (isset($data['status']) && $data['status'] !== $lead->status) {
            $changes['status'] = ['old' => $lead->status, 'new' => $data['status']];
            $lead->recordStatusChange($data['status'], Auth::id(), 'Updated from edit form');
        }

        $lead->update($data);

        foreach ($changes as $field => $change) {
            if ($field === 'status') {
                $this->logActivity($lead, 'status_changed', "Status changed from {$change['old']} to {$change['new']}", $change['old'], $change['new']);
            }
        }

        if (empty($changes)) {
            $this->logActivity($lead, 'updated', 'Lead information updated');
        }

        return redirect()->route('leads.show', $lead)
            ->with('success', 'Lead updated successfully.');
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
        ]);

        return redirect()->route('leads.index')
            ->with('success', 'Lead moved to trash.');
    }

    /**
     * Display trashed leads
     */
    public function trash(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $query = Lead::onlyTrashed()->with(['creator']);

        // Data scope also applies to the trash listing.
        $query->applyDataScope($request->user(), 'leads');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%");
            });
        }

        $leads = $query->latest('deleted_at')->paginate(15);
        return view('leads.trash', compact('leads'));
    }

    /**
     * Restore a trashed lead
     */
    public function restore($id)
    {
        $lead = Lead::onlyTrashed()->find($id);
        if (!$lead) {
            abort(404);
        }

        $this->authorize('update', $lead);

        $lead->restore();

        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => Auth::id(),
            'activity_type' => 'restored',
            'description' => "Lead '{$lead->name}' restored from trash",
        ]);

        return redirect()->route('leads.index')
            ->with('success', 'Lead restored successfully.');
    }

    /**
     * Permanently delete a lead
     */
    public function forceDelete($id)
    {
        $lead = Lead::onlyTrashed()->find($id);
        if (!$lead) {
            abort(404);
        }

        $this->authorize('delete', $lead);

        $leadName = $lead->name;
        $lead->forceDelete();

        return redirect()->route('leads.trash')
            ->with('success', "Lead '{$leadName}' permanently deleted.");
    }

    /**
     * Convert lead to customer
     */
    public function convertToCustomer(Request $request, Lead $lead)
    {
        $this->authorize('convert', $lead);

        $user = Auth::user();

        if ($lead->isConverted()) {
            return back()->with('error', 'Lead is already converted.');
        }

        $conversion = $lead->convertOrLinkCustomer($user->id, 'converted');
        $customer = $conversion['customer'];

        return redirect()->route('customers.show', $customer)
            ->with('success', $conversion['created']
                ? 'Lead converted to customer successfully.'
                : 'Lead linked to existing customer successfully.');
    }

    /**
     * Leads dashboard
     */
    public function dashboard()
    {
        $this->authorize('viewAny', Lead::class);

        $user = request()->user();

        $baseQuery = Lead::query();

        // KPI scope. No-op for the admin, so the numbers stay identical.
        $baseQuery->applyDataScope($user, 'leads');

        $totalLeads = (clone $baseQuery)->count();
        $newLeads = (clone $baseQuery)->where('status', 'new')->count();
        $contactedLeads = (clone $baseQuery)->where('status', 'contacted')->count();
        $interestedLeads = (clone $baseQuery)->where('status', 'interested')->count();
        $qualifiedLeads = (clone $baseQuery)->where('status', 'qualified')->count();
        $convertedLeads = (clone $baseQuery)->where('status', 'converted')->count();
        $lostLeads = (clone $baseQuery)->where('status', 'lost')->count();
        $conversionRate = $totalLeads > 0 ? round(($convertedLeads / $totalLeads) * 100, 1) : 0;

        $recentLeads = (clone $baseQuery)
            ->where('created_at', '>=', now()->subDays(7))
            ->count();

        $followupQuery = LeadFollowup::query();

        // Follow-up KPIs follow the same rule.
        $followupQuery->applyDataScope($user, 'followups');

        $pendingFollowups = (clone $followupQuery)
            ->where('status', 'pending')
            ->count();

        $overdueFollowups = (clone $followupQuery)
            ->where('status', 'pending')
            ->where('followup_date', '<', now())
            ->count();

        $leadsByStatus = (clone $baseQuery)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $leadsBySource = (clone $baseQuery)
            ->select('source', DB::raw('count(*) as count'))
            ->groupBy('source')
            ->orderByDesc('count')
            ->limit(5)
            ->pluck('count', 'source');

        $topSources = $leadsBySource;

        $monthlyTrends = (clone $baseQuery)
            ->select(
                DB::raw(\App\Support\MonthExpression::for('created_at').' as month'),
                DB::raw('count(*) as count')
            )
            ->where('created_at', '>=', now()->subMonths(6))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        return view('leads.dashboard', compact(
            'totalLeads',
            'newLeads',
            'contactedLeads',
            'interestedLeads',
            'qualifiedLeads',
            'convertedLeads',
            'lostLeads',
            'conversionRate',
            'recentLeads',
            'pendingFollowups',
            'overdueFollowups',
            'leadsByStatus',
            'leadsBySource',
            'topSources',
            'monthlyTrends'
        ));
    }

    /**
     * Track a specific action (call, whatsapp, etc.) as an activity
     */
    public function trackAction(Request $request, Lead $lead)
    {
        $this->authorize('update', $lead);

        $request->validate([
            'action' => 'required|string|in:call,whatsapp',
            'channel' => 'nullable|string|in:phone,whatsapp',
            'outcome' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:500',
            'attempt' => 'nullable|integer|min:1|max:10',
        ]);

        $action = $request->action;
        $channel = $request->input('channel', 'phone');
        $outcome = trim((string) $request->input('outcome', ''));
        $note = trim((string) $request->input('note', ''));
        $attempt = (int) $request->input('attempt', 0);
        $description = '';

        if ($action === 'call') {
            if ($outcome !== '') {
                $channelLabel = $channel === 'whatsapp' ? 'WhatsApp call' : 'Phone call';
                $ordinal = match ($attempt) {
                    1 => '1st',
                    2 => '2nd',
                    3 => '3rd',
                    default => ($attempt > 0 ? "{$attempt}th" : ''),
                };
                $prefix = $ordinal !== '' ? "{$ordinal} call ({$channelLabel})" : $channelLabel;
                $description = "{$prefix} — {$outcome}" . ($note !== '' ? ": {$note}" : '');
            } else {
                $description = 'Initiated a phone call';
            }
        } elseif ($action === 'whatsapp') {
            $description = 'Initiated a WhatsApp chat';
        }

        $this->logActivity(
            $lead,
            $action,
            $description,
            $outcome !== '' ? $channel : null,
            $outcome !== '' ? $outcome : null
        );

        return response()->json(['success' => true]);
    }
}
