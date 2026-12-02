<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\WaConversation;
use App\Rbac\DataScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The follow-up manager, read from the inbox's side.
 *
 * These are ordinary `lead_followups` rows whose channel happens to be WhatsApp —
 * the same records the lead profile, the calendar and the reminder job already
 * work on. That reuse is the point: a rep who finishes a chat has one thing to
 * tick, not two, and a manager's overdue list cannot show four calls waiting when
 * the hub says six.
 *
 * Mutating them is deliberately absent here. `/api/leads/{lead}/followups/{f}/…`
 * already owns reschedule, complete and cancel, along with the activity rows and
 * the meeting notifications those actions imply. Duplicating that under a
 * WhatsApp path is how two histories for one follow-up start.
 */
class WaFollowupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', LeadFollowup::class);

        $filters = $request->validate([
            'window' => ['nullable', 'in:overdue,due,today,upcoming,all'],
            'employee_id' => ['nullable', 'integer', 'exists:users,id'],
            'channel' => ['nullable', 'in:any,whatsapp,other'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $query = LeadFollowup::query()
            ->with(['lead:id,name,company,status', 'user:id,name', 'conversation:id,phone,unread_count'])
            ->where('status', 'pending')
            ->applyDataScope($request->user(), 'followups');

        $this->applyWindow($query, $filters['window'] ?? 'due');

        if (($employeeId = $filters['employee_id'] ?? null) !== null) {
            $query->where('user_id', (int) $employeeId);
        }

        match ($filters['channel'] ?? 'any') {
            'whatsapp' => $query->where('followup_type', 'whatsapp'),
            'other' => $query->where('followup_type', '!=', 'whatsapp'),
            default => $query,
        };

        // Soonest first, and overdue above everything: an unpaged list is a queue,
        // and the top of it has to be the thing that is already late.
        $query->orderBy('followup_date');

        $page = $query->paginate((int) ($filters['per_page'] ?? 40))->withQueryString();
        $now = now();

        return response()->json([
            'success' => true,
            'data' => [
                'followups' => $page->getCollection()->map(fn (LeadFollowup $f) => $this->present($f, $now)),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ],
                'counts' => $this->counts($request),
            ],
        ]);
    }

    /**
     * Book a next touch from inside a chat.
     *
     * The thread must already point at a lead. Creating a lead here would be the
     * one thing this screen could get wrong quietly — a follow-up written against
     * an invented person looks identical to a real one in every list afterwards,
     * so the answer is a 422 that sends the user to the link control instead.
     */
    public function store(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('create', LeadFollowup::class);
        $this->authorize('view', $conversation);

        if ($conversation->lead_id === null) {
            return response()->json([
                'success' => false,
                'message' => 'Link this chat to a lead first — a follow-up has to sit on a person, not on a phone number.',
            ], 422);
        }

        $validated = $request->validate([
            'followup_date' => ['required', 'date'],
            'followup_type' => ['nullable', 'in:call,email,meeting,visit,whatsapp,other'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $lead = $conversation->lead;

        if ($lead === null || ! DataScope::allowsRecord($request->user(), $lead, 'leads')) {
            return response()->json(['success' => false, 'message' => 'That lead is outside your access.'], 403);
        }

        $date = Str::limit(trim((string) $validated['followup_date']), 40, '');
        $type = $validated['followup_type'] ?? 'whatsapp';

        $followup = LeadFollowup::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'followup_date' => $date,
            'followup_type' => $type,
            'description' => Str::limit(trim((string) ($validated['description'] ?? '')), 1000, '') ?: null,
            'status' => 'pending',
            'wa_conversation_id' => $conversation->id,
        ]);

        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'activity_type' => 'followup_created',
            'description' => 'WhatsApp follow-up set for '.($followup->followup_date?->format('d M Y, h:i A') ?? $date),
            'old_value' => null,
            'new_value' => $type,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Follow-up booked.',
            'data' => $this->present($followup->load(['lead:id,name,company,status', 'user:id,name']), now()),
        ], 201);
    }

    /**
     * The tab labels, counted from the same scope the list uses.
     *
     * Three queries rather than one grouped one: the windows overlap in ways a
     * GROUP BY cannot express (overdue is inside "due"), and a number on a tab has
     * to be the number of rows that tab then shows.
     *
     * @return array<string, int>
     */
    private function counts(Request $request): array
    {
        $base = fn (): Builder => LeadFollowup::query()
            ->where('status', 'pending')
            ->applyDataScope($request->user(), 'followups');

        return [
            'overdue' => $base()->where('followup_date', '<', now())->count(),
            'today' => $base()->whereDate('followup_date', now()->toDateString())->count(),
            'upcoming' => $base()->where('followup_date', '>', now()->endOfDay())->count(),
            'whatsapp' => $base()->where('followup_type', 'whatsapp')->where('followup_date', '<=', now())->count(),
        ];
    }

    private function applyWindow(Builder $query, string $window): void
    {
        match ($window) {
            'overdue' => $query->where('followup_date', '<', now()),
            'today' => $query->whereDate('followup_date', now()->toDateString()),
            'due' => $query->where('followup_date', '<=', now()),
            'upcoming' => $query->where('followup_date', '>', now()->endOfDay()),
            default => $query,
        };
    }

    private function present(LeadFollowup $followup, $now): array
    {
        $due = $followup->followup_date;

        return [
            'id' => $followup->id,
            'lead_id' => $followup->lead_id,
            'lead' => $followup->lead ? [
                'id' => $followup->lead->id,
                'name' => $followup->lead->name,
                'company' => $followup->lead->company,
                'status' => $followup->lead->status,
            ] : null,
            'owner' => $followup->user?->name,
            'followup_type' => $followup->followup_type,
            'description' => $followup->description,
            'followup_date' => optional($due)->toIso8601String(),
            'status' => $followup->status,
            'overdue' => $due !== null && $due->lt($now),
            'hours_overdue' => $due !== null && $due->lt($now) ? (int) floor($due->diffInMinutes($now) / 60) : null,
            'conversation_id' => $followup->wa_conversation_id,
            'conversation_phone' => $followup->conversation?->phone,
            'has_unread' => (int) ($followup->conversation?->unread_count ?? 0) > 0,
        ];
    }
}
