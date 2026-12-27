<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Models\InternalTicket;
use App\Models\InternalTicketMessage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TicketController extends BaseApiController
{
    use ApiHelpers;

    /**
     * List internal tickets (own tickets for staff, all tickets for admin).
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = InternalTicket::query()
            ->with(['user:id,name,email,avatar', 'resolvedBy:id,name'])
            ->latest('id');

        if (! $user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $tickets = $query->paginate($this->perPage($request));

        return $this->paginated(
            $tickets,
            $tickets->getCollection()->map(fn (InternalTicket $t) => $this->ticketPayload($t))->values()->all(),
            'Tickets loaded.'
        );
    }

    /**
     * Create a new internal ticket.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'description' => 'required|string|max:5000',
            'priority' => ['nullable', Rule::in(array_keys(InternalTicket::PRIORITIES))],
            'category' => ['nullable', Rule::in(array_keys(InternalTicket::CATEGORIES))],
            'task_id' => 'nullable|exists:tasks,id',
        ]);

        $ticket = InternalTicket::create([
            'user_id' => $request->user()->id,
            'subject' => $validated['subject'],
            'description' => $validated['description'],
            'priority' => $validated['priority'] ?? 'high',
            'category' => $validated['category'] ?? 'other',
            'task_id' => $validated['task_id'] ?? null,
            'status' => 'open',
            'is_confidential' => true,
        ]);

        return $this->sendResponse(
            $this->ticketPayload($ticket->load(['user:id,name,email,avatar', 'messages.user']), true),
            'Ticket created.',
            201
        );
    }

    /**
     * Show a single internal ticket with its replies.
     */
    public function show(Request $request, InternalTicket $ticket)
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || (int) $ticket->user_id === (int) $user->id, 404);

        $ticket->load(['user:id,name,email,avatar', 'resolvedBy:id,name', 'messages.user:id,name,email,avatar']);

        return $this->sendResponse($this->ticketPayload($ticket, true), 'Ticket loaded.');
    }

    /**
     * Add a reply to an internal ticket.
     */
    public function reply(Request $request, InternalTicket $ticket)
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || (int) $ticket->user_id === (int) $user->id, 404);

        $validated = $request->validate([
            'message' => 'required|string|max:5000',
        ]);

        $reply = InternalTicketMessage::create([
            'internal_ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'message' => $validated['message'],
            'is_admin_note' => false,
        ]);

        return $this->sendResponse([
            'id' => $reply->id,
            'message' => $reply->message,
            'user' => $this->userBrief($user),
            'created_at' => $this->iso($reply->created_at),
        ], 'Reply posted.', 201);
    }

    /**
     * Mark an internal ticket as resolved.
     */
    public function resolve(Request $request, InternalTicket $ticket)
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || (int) $ticket->user_id === (int) $user->id, 404);

        $ticket->update([
            'status' => 'resolved',
            'resolved_by' => $user->id,
            'resolved_at' => now(),
        ]);

        return $this->sendResponse($this->ticketPayload($ticket->fresh(['user', 'resolvedBy'])), 'Ticket resolved.');
    }

    private function ticketPayload(InternalTicket $ticket, bool $detailed = false): array
    {
        $payload = [
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'category' => $ticket->category,
            'priority' => $ticket->priority,
            'status' => $ticket->status,
            'user' => $this->userBrief($ticket->relationLoaded('user') ? $ticket->user : null),
            'resolved_by' => $this->userBrief($ticket->relationLoaded('resolvedBy') ? $ticket->resolvedBy : null),
            'resolved_at' => $this->iso($ticket->resolved_at),
            'created_at' => $this->iso($ticket->created_at),
            'updated_at' => $this->iso($ticket->updated_at),
        ];

        if ($detailed) {
            $payload['replies'] = $ticket->relationLoaded('messages')
                ? $ticket->messages->map(fn (InternalTicketMessage $m) => [
                    'id' => $m->id,
                    'message' => $m->message,
                    'user' => $this->userBrief($m->relationLoaded('user') ? $m->user : null),
                    'created_at' => $this->iso($m->created_at),
                ])->values()
                : [];
        }

        return $payload;
    }
}
