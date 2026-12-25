<?php

namespace App\Http\Controllers\Api;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantToolLog;
use App\Services\Assistant\ChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Admin-only chat over the business data. Routes carry the `admin` middleware.
 */
class AssistantController extends BaseApiController
{
    public function index(Request $request)
    {
        $conversations = AssistantConversation::where('user_id', $request->user()->id)
            ->latest('updated_at')->latest('id')->limit(50)->get(['id', 'title', 'updated_at']);

        return $this->sendResponse(['conversations' => $conversations], 'Conversations loaded.');
    }

    public function show(Request $request, int $conversation)
    {
        $conversation = $this->owned($request, $conversation);

        return $this->sendResponse([
            'id' => $conversation->id,
            'title' => $conversation->title,
            'messages' => $conversation->messages()->get(['id', 'role', 'text', 'blocks', 'created_at']),
        ], 'Conversation loaded.');
    }

    public function destroy(Request $request, int $conversation)
    {
        $this->owned($request, $conversation)->delete();

        return $this->sendResponse(null, 'Conversation deleted.');
    }

    public function send(Request $request, ChatService $chat)
    {
        abort_unless(config('assistant.enabled'), 503, 'The assistant is switched off.');

        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'conversation_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $conversation = isset($data['conversation_id']) ? $this->owned($request, $data['conversation_id']) : null;

        $dayKey = 'assistant-day:'.$user->id.':'.now()->toDateString();
        abort_if(
            RateLimiter::tooManyAttempts($dayKey, (int) config('assistant.daily_limit')),
            429,
            'You have reached today\'s question limit for the assistant.'
        );
        RateLimiter::hit($dayKey, 86400);

        $history = $conversation
            ? $conversation->messages()->reorder('id', 'desc')->limit((int) config('assistant.history_messages'))
                ->get(['role', 'text', 'blocks'])->reverse()->values()->map(fn ($m) => ['role' => $m->role, 'text' => $m->text.$this->outcomes($m->blocks)])->all()
            : [];

        // Several Gemini calls can outlast PHP's default limit.
        @set_time_limit(150);

        try {
            $answer = $chat->answer($user, $history, $data['message']);
        } catch (RuntimeException $e) {
            // Nothing is saved, so the question can simply be sent again.
            return $this->sendError($e->getMessage(), [], 503);
        }

        [$conversation, $message] = DB::transaction(function () use ($conversation, $data, $answer, $user) {
            $conversation ??= AssistantConversation::create([
                'user_id' => $user->id,
                'title' => Str::limit($data['message'], 80),
            ]);
            $conversation->messages()->create(['role' => 'user', 'text' => $data['message']]);
            $message = $conversation->messages()->create([
                'role' => 'assistant',
                'text' => $answer['text'],
                'blocks' => $answer['blocks'],
                'model' => $answer['model'],
                'prompt_tokens' => $answer['prompt_tokens'],
                'output_tokens' => $answer['output_tokens'],
            ]);
            $conversation->touch();

            foreach ($answer['calls'] as $call) {
                AssistantToolLog::create($call + ['message_id' => $message->id, 'user_id' => $user->id]);
            }

            return [$conversation, $message];
        });

        return $this->sendResponse([
            'conversation_id' => $conversation->id,
            'title' => $conversation->title,
            'message' => $message->only(['id', 'role', 'text', 'blocks', 'created_at']),
        ], 'Answered.');
    }

    /**
     * Records what happened to a proposed change. `saving` claims the card, so
     * one change cannot be saved twice from two clicks or two tabs.
     */
    public function action(Request $request, int $conversation, int $message, int $block)
    {
        $state = $request->validate(['state' => ['required', 'in:saving,done,failed,cancelled']])['state'];
        $conversation = $this->owned($request, $conversation);

        return DB::transaction(function () use ($conversation, $message, $block, $state) {
            $row = $conversation->messages()->lockForUpdate()->findOrFail($message);
            $blocks = $row->blocks ?? [];
            abort_unless(($blocks[$block]['type'] ?? null) === 'confirm', 404);

            $from = $blocks[$block]['state'];
            $allowed = match ($state) {
                'saving', 'cancelled' => in_array($from, ['pending', 'failed'], true),
                default => $from === 'saving',
            };
            abort_unless($allowed, 409, 'This change was already handled.');
            abort_if($state === 'saving' && $row->created_at->lt(now()->subHour()), 409, 'This card is more than an hour old. Please ask again.');

            $blocks[$block]['state'] = $state;
            $row->update(['blocks' => $blocks]);

            return $this->sendResponse(['state' => $state], 'Noted.');
        });
    }

    /**
     * Tells the model, on later turns, what became of its proposals.
     */
    private function outcomes(?array $blocks): string
    {
        $notes = ['pending' => 'not confirmed yet', 'saving' => 'outcome unknown', 'done' => 'confirmed and saved', 'failed' => 'saving failed', 'cancelled' => 'cancelled'];

        return collect($blocks)->where('type', 'confirm')
            ->map(fn (array $b) => " [{$b['title']}: {$notes[$b['state']]}]")->implode('');
    }

    /**
     * Someone else's conversation is reported as missing.
     */
    private function owned(Request $request, int $id): AssistantConversation
    {
        return AssistantConversation::where('user_id', $request->user()->id)->findOrFail($id);
    }
}
