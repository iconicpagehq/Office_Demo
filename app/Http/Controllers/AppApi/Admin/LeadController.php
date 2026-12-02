<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\LeadNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeadController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    private const STATUSES = 'in:new,contacted,follow_up,interested,qualified,converted,won,lost';

    public function index(Request $request)
    {
        $query = Lead::with(['creator', 'assignedUser'])->applyDataScope($request->user(), 'leads');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('source')) {
            $query->where('source', $request->query('source'));
        }

        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->integer('assigned_to'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%");
            });
        }

        $leads = $query->latest()->paginate($this->perPage($request));

        return $this->paginated(
            $leads,
            $leads->getCollection()->map(fn (Lead $lead) => $this->leadPayload($lead))->values()->all(),
            'Leads loaded.'
        );
    }

    public function stats(Request $request)
    {
        $base = Lead::query()->applyDataScope($request->user(), 'leads');

        $statuses = ['new', 'contacted', 'follow_up', 'interested', 'qualified', 'converted', 'won', 'lost'];
        $counts = [];
        foreach ($statuses as $status) {
            $counts[$status] = (clone $base)->where('status', $status)->count();
        }

        $followups = LeadFollowup::query()->where('status', 'pending');
        $followups->applyDataScope($request->user(), 'followups');

        return $this->sendResponse([
            'total' => (clone $base)->count(),
            'by_status' => $counts,
            'new_this_week' => (clone $base)->where('created_at', '>=', now()->subDays(7))->count(),
            'pending_followups' => (clone $followups)->count(),
            'overdue_followups' => (clone $followups)->where('followup_date', '<', now())->count(),
        ], 'Lead statistics loaded.');
    }

    public function show(Request $request, Lead $lead)
    {
        $this->ensureVisible($request, $lead);

        $lead->load([
            'creator',
            'assignedUser',
            'notes.user',
            'followups.user',
            'activities.user',
            'convertedCustomer',
        ]);

        return $this->sendResponse($this->leadPayload($lead, true), 'Lead loaded.');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'source' => 'nullable|string|max:255',
            'status' => 'nullable|' . self::STATUSES,
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        $lead = Lead::create([
            ...$validated,
            'status' => $validated['status'] ?? 'new',
            'created_by' => $request->user()->id,
        ]);

        $this->logActivity($lead, $request->user()->id, 'created', 'Lead created');

        return $this->sendResponse($this->leadPayload($lead->load(['creator', 'assignedUser'])), 'Lead created.', 201);
    }

    public function update(Request $request, Lead $lead)
    {
        $this->ensureVisible($request, $lead);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|max:255',
            'phone' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'source' => 'nullable|string|max:255',
            'status' => 'nullable|' . self::STATUSES,
            'assigned_to' => 'nullable|exists:users,id',
            'extra_fields' => 'nullable|array',
            'extra_fields.*' => 'nullable|string|max:1000',
        ]);

        $oldStatus = $lead->status;
        $lead->update($validated);

        if (isset($validated['status']) && $validated['status'] !== $oldStatus) {
            $this->logActivity($lead, $request->user()->id, 'status_changed', "Status changed from {$oldStatus} to {$validated['status']}", $oldStatus, $validated['status']);
        } else {
            $this->logActivity($lead, $request->user()->id, 'updated', 'Lead updated');
        }

        return $this->sendResponse($this->leadPayload($lead->fresh()->load(['creator', 'assignedUser'])), 'Lead updated.');
    }

    public function updateStatus(Request $request, Lead $lead)
    {
        $this->ensureVisible($request, $lead);

        $validated = $request->validate([
            'status' => 'required|' . self::STATUSES,
            'notes' => 'nullable|string|max:1000',
        ]);

        $lead->recordStatusChange($validated['status'], $request->user()->id, $validated['notes'] ?? null);

        return $this->sendResponse($this->leadPayload($lead->fresh()), 'Lead status updated.');
    }

    public function destroy(Request $request, Lead $lead)
    {
        $this->ensureVisible($request, $lead);
        $lead->delete();

        return $this->sendResponse([], 'Lead moved to trash.');
    }

    public function addNote(Request $request, Lead $lead)
    {
        $this->ensureVisible($request, $lead);

        $validated = $request->validate([
            'note' => 'required|string|max:5000',
            'is_internal' => 'nullable|boolean',
        ]);

        $note = LeadNote::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'note' => $validated['note'],
            'is_internal' => (bool) ($validated['is_internal'] ?? false),
        ]);

        return $this->sendResponse($this->leadNotePayload($note->load('user')), 'Note added.', 201);
    }

    public function deleteNote(Request $request, Lead $lead, LeadNote $note)
    {
        abort_unless((int) $note->lead_id === (int) $lead->id, 404);
        $note->delete();

        return $this->sendResponse([], 'Note deleted.');
    }

    public function addFollowup(Request $request, Lead $lead)
    {
        $this->ensureVisible($request, $lead);

        $validated = $request->validate([
            'followup_date' => 'required|date',
            'followup_type' => 'required|in:call,email,meeting,visit,other',
            'description' => 'nullable|string|max:1000',
            'agenda' => 'nullable|string|max:2000',
            'meeting_link' => 'nullable|string|max:500',
            'meeting_platform' => 'nullable|string|in:jitsi,google_meet,zoom,custom',
        ]);

        $followup = LeadFollowup::create([
            ...$validated,
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'status' => 'pending',
        ]);

        return $this->sendResponse($this->followupPayload($followup->load('user')), 'Follow-up scheduled.', 201);
    }

    public function completeFollowup(Request $request, Lead $lead, LeadFollowup $followup)
    {
        abort_unless((int) $followup->lead_id === (int) $lead->id, 404);
        $followup->markAsCompleted();

        return $this->sendResponse($this->followupPayload($followup->fresh()), 'Follow-up completed.');
    }

    public function convert(Request $request, Lead $lead)
    {
        $this->ensureVisible($request, $lead);

        if ($lead->isConverted()) {
            return $this->sendError('This lead has already been converted.', [], 400);
        }

        $customer = DB::transaction(function () use ($request, $lead) {
            $customer = Customer::create([
                'name' => $lead->name,
                'email' => $lead->email,
                'phone' => $lead->phone,
                'company' => $lead->company,
                'status' => 'active',
                'created_by' => $request->user()->id,
            ]);

            $lead->update([
                'status' => 'converted',
                'converted_to_customer_id' => $customer->id,
            ]);

            return $customer;
        });

        $this->logActivity($lead, $request->user()->id, 'converted', "Converted to customer #{$customer->id}");

        return $this->sendResponse([
            'lead' => $this->leadPayload($lead->fresh()),
            'customer' => $this->customerPayload($customer),
        ], 'Lead converted to a customer.');
    }

    private function ensureVisible(Request $request, Lead $lead): void
    {
        $visible = Lead::query()
            ->applyDataScope($request->user(), 'leads')
            ->whereKey($lead->getKey())
            ->exists();

        abort_unless($visible, 404);
    }

    private function logActivity(Lead $lead, int $userId, string $type, string $description, ?string $old = null, ?string $new = null): void
    {
        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $userId,
            'activity_type' => $type,
            'description' => $description,
            'old_value' => $old,
            'new_value' => $new,
        ]);
    }
}