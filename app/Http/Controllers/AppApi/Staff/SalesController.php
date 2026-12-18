<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Http\Controllers\LeadFollowupController;
use App\Http\Controllers\SalesTrackingController;
use App\Http\Controllers\TeamController;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\User;
use App\Rbac\DataScope;
use App\Services\LeadService;
use Illuminate\Http\Request;

class SalesController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function leads(Request $request)
    {
        $query = DataScope::applyToLeads(
            Lead::query()->with(['assignee', 'creator', 'service']),
            $request->user()
        );

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $leads = $query->latest()->paginate($this->perPage($request));

        return $this->paginated(
            $leads,
            $leads->getCollection()->map(fn (Lead $lead) => $this->leadPayload($lead))->values()->all(),
            'Leads loaded.'
        );
    }

    public function showLead(Request $request, Lead $lead)
    {
        $lead = DataScope::applyToLeads(Lead::query(), $request->user())
            ->with([
                'assignee',
                'creator',
                'service',
                'activities' => fn ($q) => $q->with('user')->latest('id'),
                'followups' => fn ($q) => $q->with('user')->orderBy('scheduled_at'),
            ])
            ->findOrFail($lead->id);

        return $this->sendResponse($this->leadPayload($lead, true), 'Lead loaded.');
    }

    public function storeLead(Request $request, LeadService $leadService)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'company' => 'nullable|string|max:255',
            'source' => 'nullable|string|max:100',
            'status' => 'nullable|string|max:50',
            'estimated_value' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:5000',
        ]);

        $validated['assigned_to'] = $request->user()->id;
        $validated['created_by'] = $request->user()->id;
        $lead = $leadService->createLead($validated, $request->user()->id);

        return $this->sendResponse(
            $this->leadPayload($lead->load(['assignee', 'creator', 'service'])),
            'Lead created.',
            201
        );
    }

    public function updateLeadStatus(Request $request, Lead $lead, LeadService $leadService)
    {
        $lead = DataScope::applyToLeads(Lead::query(), $request->user())->findOrFail($lead->id);

        $validated = $request->validate([
            'status' => 'required|string|max:50',
            'lost_reason' => 'nullable|string|max:255',
        ]);

        $lead = $leadService->updateStatus($lead, $validated['status'], $request->user()->id, $validated['lost_reason'] ?? null);

        return $this->sendResponse(
            $this->leadPayload($lead->load(['assignee', 'creator', 'service'])),
            'Lead status updated.'
        );
    }

    public function addNote(Request $request, Lead $lead)
    {
        $lead = DataScope::applyToLeads(Lead::query(), $request->user())->findOrFail($lead->id);

        $validated = $request->validate([
            'description' => 'required|string|max:5000',
            'type' => 'nullable|string|in:note,call,email,meeting',
        ]);

        $activity = LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'type' => $validated['type'] ?? 'note',
            'description' => $validated['description'],
        ]);

        return $this->sendResponse([
            'id' => $activity->id,
            'type' => $activity->type,
            'description' => $activity->description,
            'user' => $this->userBrief($request->user()),
            'created_at' => $this->iso($activity->created_at),
        ], 'Note added.', 201);
    }

    public function addFollowup(Request $request, Lead $lead)
    {
        $lead = DataScope::applyToLeads(Lead::query(), $request->user())->findOrFail($lead->id);

        $validated = $request->validate([
            'scheduled_at' => 'required|date',
            'type' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:2000',
        ]);

        $followup = LeadFollowup::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'scheduled_at' => $validated['scheduled_at'],
            'type' => $validated['type'] ?? 'call',
            'notes' => $validated['notes'] ?? null,
        ]);

        return $this->sendResponse([
            'id' => $followup->id,
            'type' => $followup->type,
            'scheduled_at' => $this->iso($followup->scheduled_at),
            'notes' => $followup->notes,
            'completed' => false,
        ], 'Follow-up scheduled.', 201);
    }

    public function completeFollowup(Request $request, Lead $lead, LeadFollowup $followup)
    {
        $lead = DataScope::applyToLeads(Lead::query(), $request->user())->findOrFail($lead->id);
        abort_unless((int) $followup->lead_id === (int) $lead->id, 404);

        $followup->update(['completed_at' => now()]);

        return $this->sendResponse([
            'id' => $followup->id,
            'completed' => true,
            'completed_at' => $this->iso($followup->completed_at),
        ], 'Follow-up marked complete.');
    }

    public function followupsCalendar(Request $request, LeadFollowupController $controller)
    {
        $request->headers->set('Accept', 'application/json');

        return $controller->calendar($request);
    }

    public function salesTracking(Request $request, SalesTrackingController $controller)
    {
        $request->headers->set('Accept', 'application/json');

        return $controller->index($request);
    }

    public function team(Request $request, TeamController $controller)
    {
        $request->headers->set('Accept', 'application/json');

        return $controller->index($request);
    }

    public function teamMember(Request $request, User $user, TeamController $controller)
    {
        $request->headers->set('Accept', 'application/json');

        return $controller->show($request, $user);
    }
}
