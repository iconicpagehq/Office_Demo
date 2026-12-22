<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Models\TeamConversation;
use App\Models\TeamMessage;
use App\Models\User;
use App\Services\TeamChatService;
use Illuminate\Http\Request;

class TeamChatController extends BaseApiController
{
    use ApiHelpers;

    public function __construct(private readonly TeamChatService $chat)
    {
    }

    /**
     * List 1-to-1 Team Chat threads for the authenticated staff member.
     */
    public function index(Request $request)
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
                'last_message' => $last?->body,
                'last_message_at' => $this->iso($conv->last_message_at ?? $last?->created_at),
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

        $threads = $peersQuery->get()->map(function (User $peer) use ($convByPeer, $unreadBySender) {
            $meta = $convByPeer[$peer->id] ?? null;

            return [
                'user_id' => $peer->id,
                'name' => $peer->name,
                'email' => $peer->email,
                'avatar_url' => $peer->avatar_url,
                'designation' => $peer->designation,
                'last_message' => $meta['last_message'] ?? null,
                'unread_count' => (int) ($unreadBySender[$peer->id] ?? 0),
                'last_message_at' => $meta['last_message_at'] ?? null,
            ];
        })->sortByDesc(fn (array $item) => $item['last_message_at'] ?? '0000-00-00')->values();

        return $this->sendResponse($threads, 'Team chat threads loaded.');
    }

    /**
     * List messages in a 1-to-1 thread with the given colleague.
     */
    public function messages(Request $request, int $userId)
    {
        $me = $request->user();
        $peer = User::query()->where('is_active', true)->findOrFail($userId);

        $conversation = TeamConversation::findBetween($me->id, $peer->id);
        $messages = collect();

        if ($conversation) {
            $this->chat->markConversationRead($conversation, $me);
            $messages = $conversation->messages()
                ->orderBy('id')
                ->limit(100)
                ->get()
                ->map(fn (TeamMessage $m) => [
                    'id' => $m->id,
                    'body' => $m->body,
                    'sender_id' => $m->sender_id,
                    'receiver_id' => $m->receiver_id,
                    'message_type' => $m->message_type,
                    'created_at' => $this->iso($m->created_at),
                ])->values();
        }

        return $this->sendResponse($messages, 'Messages loaded.');
    }

    /**
     * Send a 1-to-1 message to the given colleague.
     */
    public function send(Request $request, int $userId)
    {
        $me = $request->user();
        $peer = User::query()->where('is_active', true)->findOrFail($userId);

        $validated = $request->validate([
            'body' => 'required|string|max:4000',
        ]);

        $message = $this->chat->sendDirect($me, $peer, $validated['body']);

        return $this->sendResponse([
            'id' => $message->id,
            'body' => $message->body,
            'sender_id' => $message->sender_id,
            'receiver_id' => $message->receiver_id,
            'message_type' => $message->message_type,
            'created_at' => $this->iso($message->created_at),
        ], 'Message sent.', 201);
    }
}
