<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\User;
use App\Models\WaChatTag;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\NotificationDispatcher;
use App\Services\WaConversationService;
use App\Support\WaPhone;
use App\Support\WaPresentation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The shared inbox: the chat list and one thread.
 *
 * Reads are built so the SPA never has to ask twice — the list carries the last
 * message preview it renders, and the thread carries its notes, tags and CRM
 * panel in the same response. Visibility comes from WaConversation::visibleTo,
 * the exact scope the policy uses, so a row cannot be opened by id that the list
 * refused to show.
 */
class WaConversationController extends Controller
{
    /** Per page, and capped: an inbox that loads a year of chats is not usable. */
    private const PER_PAGE = 30;

    public function __construct(
        private readonly WaConversationService $threads,
        private readonly NotificationDispatcher $notifications,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaConversation::class);

        $user = $request->user();
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:'.implode(',', WaConversation::STATUSES)],
            'assignee' => ['nullable', 'string', 'max:20'],
            'tag' => ['nullable', 'integer', 'min:1'],
            'priority' => ['nullable', 'string', 'in:'.implode(',', WaConversation::PRIORITIES)],
            'unread' => ['nullable', 'in:1,true'],
            'needs_reply' => ['nullable', 'in:1,true'],
            'archived' => ['nullable', 'in:1,true'],
            'lead_status' => ['nullable', 'string', 'max:40'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = WaConversation::query()
            ->visibleTo($user)
            ->with(['assignee:id,name', 'lead:id,name,status', 'contact:id,phone,push_name,saved_name', 'tags:id,name,color']);

        // Archived is its own view rather than a filter you can combine: the chat
        // list is either the working queue or the cupboard, never both.
        empty($filters['archived']) ? $query->whereNull('archived_at') : $query->whereNotNull('archived_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }

        if (! empty($filters['tag'])) {
            $query->whereHas('tags', fn ($q) => $q->where('wa_chat_tags.id', (int) $filters['tag']));
        }

        if (! empty($filters['unread'])) {
            $query->where('unread_count', '>', 0);
        }

        if (! empty($filters['needs_reply'])) {
            $query->where('last_message_direction', WaMessage::DIRECTION_IN)
                ->whereNot('status', WaConversation::STATUS_CLOSED);
        }

        if (! empty($filters['lead_status'])) {
            $query->whereHas('lead', fn ($q) => $q->where('status', $filters['lead_status']));
        }

        $this->applyAssigneeFilter($query, $user, (string) ($filters['assignee'] ?? ''));

        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $this->applySearch($query, trim((string) $filters['q']));
        }

        // Pinned first, then most recent activity: the two things that decide
        // where a salesperson's eye goes in a chat list.
        $page = $query
            ->orderByDesc('pinned_at')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? self::PER_PAGE))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => [
                'conversations' => $page->getCollection()->map(fn (WaConversation $c) => $this->presentListItem($c, $user)),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
                'statuses' => WaConversation::STATUSES,
                'priorities' => WaConversation::PRIORITIES,
            ],
        ]);
    }

    /**
     * One thread, oldest-first page of messages, plus everything the right-hand
     * panel and the composer need. Opening a thread marks it read: that is what
     * "unread" means in every inbox, and making the user press a second control
     * to clear a badge only produces stale badges.
     */
    public function show(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $conversation->loadMissing(['lead.assignedUser:id,name', 'contact', 'assignee:id,name', 'tags:id,name,color', 'notes.author:id,name']);

        $before = (int) $request->query('before_id', 0);
        $limit = min(100, max(10, (int) $request->query('limit', 40)));

        $messages = $conversation->messages()
            ->with('replyTo:id,body,direction,sender_name,message_type')
            ->when($before > 0, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $messages->count() > $limit;
        $page = $messages->take($limit)->sortBy('id')->values();

        // Read before clearing: markRead() moves last_read_at to now, and the
        // divider has to sit where the reader actually left off.
        $firstUnread = $this->firstUnreadId($conversation);

        if ($before === 0) {
            $conversation->markRead();
        }

        $followups = LeadFollowup::query()
            ->with('user:id,name')
            ->where('wa_conversation_id', $conversation->id)
            ->orderBy('followup_date')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'conversation' => $this->presentDetail($conversation),
                'messages' => $page->map(fn (WaMessage $m) => $this->presentMessage($m)),
                'first_unread_id' => $firstUnread,
                'has_more' => $hasMore,
                'oldest_id' => $page->first()?->id,
                'notes' => $conversation->notes->map(fn ($n) => [
                    'id' => $n->id,
                    'body' => $n->body,
                    'author' => $n->author?->name,
                    'author_id' => $n->user_id,
                    'created_at' => optional($n->created_at)->toIso8601String(),
                ]),
                'followups' => $followups->map(fn ($f) => [
                    'id' => $f->id,
                    'due' => optional($f->followup_date)->toIso8601String(),
                    'status' => $f->status,
                    'note' => $f->description,
                    'assignee' => $f->user?->name,
                ]),
                'quick_replies' => WaTemplate::query()
                    ->active()
                    ->orderBy('name')
                    ->get(['id', 'name', 'body', 'shortcut', 'category'])
                    ->map(fn ($t) => [
                        'id' => $t->id,
                        'name' => $t->name,
                        'shortcut' => $t->shortcut,
                        'category' => $t->category,
                        'body' => $t->body,
                        'unresolved' => $t->unresolved(WaTemplate::contextFor($conversation->lead, $conversation, $request->user())),
                    ]),
                'can' => [
                    'send' => $request->user()->can('whatsapp.send') && $conversation->archived_at === null,
                    'manage' => $request->user()->can('whatsapp.manage'),
                    'assign' => $request->user()->can('whatsapp.assign'),
                    'edit' => $request->user()->can('update', $conversation),
                ],
                // Only people who can actually own a chat are offered as owners,
                // and only to somebody allowed to hand one over.
                'employees' => $request->user()->can('whatsapp.manage')
                    ? User::permission('whatsapp.send')->where('users.is_active', true)->orderBy('users.name')->limit(60)
                        ->get(['users.id', 'users.name'])
                        ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => $u->name])
                        ->all()
                    : [],
            ],
        ]);
    }

    /**
     * Every thread-level edit in one place.
     *
     * Status, priority, owner, draft and the pin/mute/archive flags all behave the
     * same way — set a field, keep the chat list honest about it — and splitting
     * them across six endpoints would be six chances to forget one.
     */
    public function update(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('update', $conversation);

        $validated = $request->validate([
            'status' => ['sometimes', 'string', 'in:'.implode(',', WaConversation::STATUSES)],
            'priority' => ['sometimes', 'string', 'in:'.implode(',', WaConversation::PRIORITIES)],
            'assignee_id' => ['nullable', 'exists:users,id'],
            'draft' => ['nullable', 'string', 'max:4096'],
            'pinned' => ['sometimes', 'boolean'],
            'muted' => ['sometimes', 'boolean'],
            'archived' => ['sometimes', 'boolean'],
        ]);

        $previousAssignee = $conversation->assignee_id;
        $changes = [];

        if (array_key_exists('assignee_id', $validated) && (int) $previousAssignee !== (int) $validated['assignee_id']) {
            // Picking up an unassigned chat is open to anyone who can work the
            // inbox; aiming a thread at somebody else is not.
            $claimingForSelf = $validated['assignee_id'] !== null && (int) $validated['assignee_id'] === (int) $request->user()->id;

            if (! $claimingForSelf) {
                $this->authorize('reassign', $conversation);
            }
        }

        foreach (['status', 'priority'] as $field) {
            if (array_key_exists($field, $validated)) {
                $changes[$field] = $validated[$field];
            }
        }

        if (array_key_exists('assignee_id', $validated)) {
            $changes['assignee_id'] = $validated['assignee_id'];
        }

        if (array_key_exists('draft', $validated)) {
            $body = trim((string) $validated['draft']);
            $changes['draft'] = $body === '' ? null : Str::limit($body, 4000);
        }

        foreach (['pinned' => 'pinned_at', 'muted' => 'muted_at', 'archived' => 'archived_at'] as $flag => $column) {
            if (array_key_exists($flag, $validated)) {
                $changes[$column] = $validated[$flag] ? now() : null;
            }
        }

        if ($changes !== []) {
            $conversation->forceFill($changes)->save();
        }

        if (array_key_exists('assignee_id', $validated) && (int) $previousAssignee !== (int) $conversation->assignee_id) {
            $newOwner = $conversation->assignee_id ? User::find($conversation->assignee_id) : null;

            if ($newOwner !== null) {
                $this->notifications->waChatAssigned($conversation, $previousAssignee ? User::find($previousAssignee) : null, $newOwner, $previousAssignee !== null);
            }
        }

        return response()->json(['success' => true, 'data' => $this->presentDetail($conversation->fresh())]);
    }

    /**
     * Point a thread at a lead, or detach it.
     *
     * Never creates a lead: an inbound message is not evidence that somebody
     * belongs in the pipeline, and a duplicate lead is worse than an unlinked
     * chat. The composer offers "create lead" as its own deliberate action.
     */
    public function linkLead(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('update', $conversation);

        $validated = $request->validate([
            'lead_id' => ['nullable', 'exists:leads,id'],
        ]);

        $lead = array_key_exists('lead_id', $validated) && $validated['lead_id'] !== null
            ? Lead::query()->applyDataScope($request->user(), 'leads')->find($validated['lead_id'])
            : null;

        if ($validated['lead_id'] !== null && $lead === null) {
            return response()->json(['success' => false, 'message' => 'That lead does not exist or is outside your access.'], 422);
        }

        $this->threads->linkLead($conversation, $lead);

        return response()->json(['success' => true, 'data' => $this->presentDetail($conversation->fresh())]);
    }

    /**
     * Remove a thread from the inbox.
     *
     * The messages stay: they are the record of what the office told a customer,
     * and deleting a conversation should not be able to erase evidence. The number
     * keeps its contact row, so a re-write lands in a thread with its history.
     */
    public function destroy(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('delete', $conversation);

        $conversation->delete();

        return response()->json(['success' => true, 'message' => 'Conversation removed. The messages stay in the log.']);
    }

    /**
     * "me", "none", or an employee id — the three ways the inbox gets filtered.
     */
    private function applyAssigneeFilter(Builder $query, User $user, string $assignee): void
    {
        if ($assignee === '') {
            return;
        }

        if ($assignee === 'me') {
            $query->where('assignee_id', $user->id);

            return;
        }

        if ($assignee === 'none') {
            $query->whereNull('assignee_id');

            return;
        }

        if (ctype_digit($assignee)) {
            $query->where('assignee_id', (int) $assignee);
        }
    }

    /**
     * Name, number or message text.
     *
     * The text search is a `like` over the messages already attached to a thread,
     * which is what the indexes can serve. A full-text index over every message is
     * the next step if this table grows past a few hundred thousand rows.
     */
    private function applySearch(Builder $query, string $term): void
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
        $digits = WaPhone::normalize($term);

        $query->where(function ($w) use ($like, $digits): void {
            $w->where('last_message_body', 'like', $like)
                ->orWhereHas('lead', fn ($q) => $q->where('name', 'like', $like)->orWhere('company', 'like', $like))
                ->orWhereHas('contact', fn ($q) => $q->where('saved_name', 'like', $like)->orWhere('push_name', 'like', $like));

            if ($digits !== null) {
                $w->orWhere('phone', 'like', '%'.$digits.'%');
            }
        });
    }

    /**
     * The first inbound line after the reader's mark — where the divider goes.
     *
     * `unread_count` is a counter, not a pointer, so the position has to be read
     * off the rows. A thread never opened has no mark and divides at its first
     * inbound message, which is the same thing a chat app does.
     */
    private function firstUnreadId(WaConversation $conversation): ?int
    {
        $mark = $conversation->last_read_at;

        return $conversation->messages()
            ->where('direction', WaMessage::DIRECTION_IN)
            ->orderBy('id')
            ->get(['id', 'created_at'])
            ->first(fn (WaMessage $m) => $mark === null
                || ($m->created_at !== null && $m->created_at->greaterThan($mark)))?->id;
    }

    private function presentListItem(WaConversation $conversation, User $user): array
    {
        return [
            'id' => $conversation->id,
            'phone' => $conversation->phone,
            'name' => $conversation->displayName(),
            'status' => $conversation->status,
            'priority' => $conversation->priority,
            'unread_count' => (int) $conversation->unread_count,
            'needs_reply' => $conversation->needsReply(),
            'pinned' => $conversation->pinned_at !== null,
            'muted' => $conversation->muted_at !== null,
            'archived' => $conversation->archived_at !== null,
            'is_mine' => (int) $conversation->assignee_id === (int) $user->id,
            'assignee' => $conversation->assignee?->name,
            'assignee_id' => $conversation->assignee_id,
            'lead' => $conversation->lead ? [
                'id' => $conversation->lead->id,
                'name' => $conversation->lead->name,
                'status' => $conversation->lead->status,
            ] : null,
            'tags' => $conversation->tags->map(fn (WaChatTag $t) => ['id' => $t->id, 'name' => $t->name, 'color' => $t->color]),
            'last_message' => [
                'id' => $conversation->last_message_id,
                'body' => $conversation->last_message_body,
                'direction' => $conversation->last_message_direction,
                'status' => $conversation->last_message_status,
                'at' => optional($conversation->last_message_at)->toIso8601String(),
            ],
        ];
    }

    private function presentDetail(WaConversation $conversation): array
    {
        $conversation->loadMissing(['lead.assignedUser:id,name', 'contact', 'assignee:id,name', 'tags:id,name,color', 'creator:id,name']);

        return array_merge($this->presentListItem($conversation, request()->user()), [
            'draft' => $conversation->draft,
            'contact' => $conversation->contact ? [
                'id' => $conversation->contact->id,
                'saved_name' => $conversation->contact->saved_name,
                'push_name' => $conversation->contact->push_name,
                'company' => $conversation->contact->company,
                'email' => $conversation->contact->email,
                'opted_out_at' => optional($conversation->contact->opted_out_at)->toIso8601String(),
                'customer_id' => $conversation->contact->customer_id,
            ] : null,
            'created_by' => $conversation->creator?->name,
            'last_read_at' => optional($conversation->last_read_at)->toIso8601String(),
            'first_inbound_at' => optional($conversation->first_inbound_at)->toIso8601String(),
            'first_outbound_at' => optional($conversation->first_outbound_at)->toIso8601String(),
            'lead_assigned_to' => $conversation->lead?->assignedUser?->name,
        ]);
    }

    /**
     * One bubble. `media` is present only when there are bytes to fetch, and the
     * URL is the authenticated endpoint — never a storage path.
     */
    private function presentMessage(WaMessage $message): array
    {
        return WaPresentation::message($message);
    }
}
