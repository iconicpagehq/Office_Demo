<?php

namespace App\Http\Controllers\Api;

use App\Models\Task;
use App\Models\TeamConversation;
use App\Models\TeamMessage;
use App\Models\User;
use App\Services\TeamChatService;
use Illuminate\Http\Request;

class TeamChatController extends BaseApiController
{
    public function __construct(private readonly TeamChatService $chat)
    {
    }

    public function conversations(Request $request)
    {
        $me = $request->user();
        $search = trim((string) $request->query('search', ''));

        $conversations = TeamConversation::query()
            ->where('user_one_id', $me->id)
            ->orWhere('user_two_id', $me->id)
            ->with(['messages' => fn ($q) => $q->latest('id')->limit(1)])
            ->get();

        $unreadBySender = TeamMessage::query()
            ->where('receiver_id', $me->id)
            ->whereNull('read_at')
            ->selectRaw('sender_id, COUNT(*) as unread_count')
            ->groupBy('sender_id')
            ->pluck('unread_count', 'sender_id');

        $convByPeer = [];
        foreach ($conversations as $conv) {
            $peerId = (int) ($conv->user_one_id === $me->id ? $conv->user_two_id : $conv->user_one_id);
            $last = $conv->messages->first();
            $convByPeer[$peerId] = [
                'conversation_id' => $conv->id,
                'last_message_at' => $conv->last_message_at?->toIso8601String(),
                'last_message' => $last ? [
                    'id' => $last->id,
                    'body' => $last->body,
                    'message_type' => $last->message_type,
                    'sender_id' => $last->sender_id,
                    'created_at' => $last->created_at?->toIso8601String(),
                ] : null,
            ];
        }

        $peersQuery = User::query()
            ->where('id', '!=', $me->id)
            ->where('is_active', true)
            ->select(['id', 'name', 'email', 'avatar', 'designation']);

        if ($search !== '') {
            $peersQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('designation', 'like', "%{$search}%");
            });
        }

        $items = $peersQuery->get()->map(function (User $peer) use ($convByPeer, $unreadBySender) {
            $meta = $convByPeer[$peer->id] ?? null;

            return [
                'user' => [
                    'id' => $peer->id,
                    'name' => $peer->name,
                    'email' => $peer->email,
                    'avatar_url' => $peer->avatar_url,
                    'designation' => $peer->designation,
                ],
                'conversation_id' => $meta['conversation_id'] ?? null,
                'last_message_at' => $meta['last_message_at'] ?? null,
                'last_message' => $meta['last_message'] ?? null,
                'unread_count' => (int) ($unreadBySender[$peer->id] ?? 0),
            ];
        })->sortByDesc(function ($item) {
            return $item['last_message_at'] ?? '0000-00-00';
        })->values();

        return $this->sendResponse([
            'conversations' => $items,
            'total_unread' => (int) $unreadBySender->sum(),
        ], 'Conversations loaded.');
    }

    public function unreadCount(Request $request)
    {
        $count = TeamMessage::query()
            ->where('receiver_id', $request->user()->id)
            ->whereNull('read_at')
            ->count();

        return $this->sendResponse(['unread_count' => $count], 'Unread count loaded.');
    }

    public function messages(Request $request, User $user)
    {
        $me = $request->user();
        if ($me->id === $user->id) {
            return $this->sendError('Cannot open a chat with yourself.', [], 422);
        }

        $conversation = $this->chat->findOrCreateConversation($me->id, $user->id);

        TeamMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('receiver_id', $me->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        $messages = TeamMessage::query()
            ->where('conversation_id', $conversation->id)
            ->with([
                'sender:id,name,email,avatar,designation',
                'task:id,title,status,priority,due_date',
            ])
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (TeamMessage $m) => $this->serializeMessage($m));

        return $this->sendResponse([
            'conversation_id' => $conversation->id,
            'peer' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar_url' => $user->avatar_url,
                'designation' => $user->designation,
            ],
            'messages' => $messages,
        ], 'Messages loaded.');
    }

    public function send(Request $request, User $user)
    {
        $me = $request->user();
        if ($me->id === $user->id) {
            return $this->sendError('Cannot send a chat message to yourself.', [], 422);
        }

        $data = $request->validate([
            'body' => 'required|string|max:4000',
            'task_id' => 'nullable|integer|exists:tasks,id',
        ]);

        $task = ! empty($data['task_id']) ? Task::find($data['task_id']) : null;
        $message = $this->chat->sendMessage($me, $user, trim($data['body']), $task, 'text');
        $message->loadMissing([
            'sender:id,name,email,avatar,designation',
            'task:id,title,status,priority,due_date',
        ]);

        return $this->sendResponse([
            'message' => $this->serializeMessage($message),
        ], 'Message sent.', 201);
    }

    public function markRead(Request $request, User $user)
    {
        $me = $request->user();
        $conversation = $this->chat->findOrCreateConversation($me->id, $user->id);

        $updated = TeamMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('receiver_id', $me->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return $this->sendResponse(['marked_read' => $updated], 'Marked as read.');
    }

    private function serializeMessage(TeamMessage $m): array
    {
        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'sender_id' => $m->sender_id,
            'receiver_id' => $m->receiver_id,
            'task_id' => $m->task_id,
            'message_type' => $m->message_type,
            'body' => $m->body,
            'metadata' => $m->metadata,
            'read_at' => $m->read_at?->toIso8601String(),
            'created_at' => $m->created_at?->toIso8601String(),
            'sender' => $m->sender ? [
                'id' => $m->sender->id,
                'name' => $m->sender->name,
                'avatar_url' => $m->sender->avatar_url,
                'designation' => $m->sender->designation,
            ] : null,
            'task' => $m->task ? [
                'id' => $m->task->id,
                'title' => $m->task->title,
                'status' => $m->task->status,
                'priority' => $m->task->priority,
                'due_date' => $m->task->due_date?->toDateString(),
            ] : null,
        ];
    }
}
