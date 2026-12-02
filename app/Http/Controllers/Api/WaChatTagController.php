<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WaChatTag;
use App\Models\WaConversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shared tag vocabulary, and its use on threads.
 *
 * Tags are company-wide rows rather than per-user free text: "warm" has to mean
 * the same thing in the inbox filter, an automation condition and a campaign
 * audience, or the three stop agreeing. Creating one is `whatsapp.manage` for
 * that reason; applying one is anything that may edit the chat.
 */
class WaChatTagController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaConversation::class);

        $tags = WaChatTag::query()
            ->where('is_active', true)
            ->withCount('conversations')
            ->orderBy('name')
            ->get()
            ->map(fn (WaChatTag $tag) => [
                'id' => $tag->id,
                'name' => $tag->name,
                'color' => $tag->color,
                'threads' => (int) $tag->conversations_count,
            ]);

        return response()->json(['success' => true, 'data' => $tags]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', WaChatTag::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'in:'.implode(',', WaChatTag::COLORS)],
        ]);

        $name = WaChatTag::normaliseName($validated['name']);

        if ($name === '') {
            return response()->json(['success' => false, 'message' => 'That tag name has no letters or numbers in it.'], 422);
        }

        $existing = WaChatTag::query()->where('name', $name)->first();

        if ($existing !== null) {
            // Re-using the row is the point of a shared vocabulary: two tags
            // spelled the same way would split every filter that uses them.
            $existing->forceFill(['is_active' => true])->save();

            return response()->json(['success' => true, 'data' => ['id' => $existing->id, 'name' => $existing->name, 'color' => $existing->color]]);
        }

        $tag = WaChatTag::query()->create([
            'name' => $name,
            'color' => WaChatTag::colourFor($validated['color'] ?? null),
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'data' => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color]], 201);
    }

    /**
     * Retire rather than delete when threads still carry the tag: the alternative
     * is a chat history that references a label which no longer exists.
     */
    public function destroy(Request $request, WaChatTag $tag): JsonResponse
    {
        $this->authorize('delete', $tag);

        if ($tag->conversations()->exists()) {
            $tag->forceFill(['is_active' => false])->save();

            return response()->json([
                'success' => true,
                'message' => 'The tag is retired: no new thread can be labelled with it, and the '. $tag->conversations()->count().' chats that carry it keep their history.',
            ]);
        }

        $tag->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Put a tag on a thread, by id or by a name that gets created on the spot.
     */
    public function attach(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('update', $conversation);

        $validated = $request->validate([
            'tag_id' => ['required_without:name', 'nullable', 'integer', 'exists:wa_chat_tags,id'],
            'name' => ['nullable', 'string', 'max:60'],
        ]);

        $tag = null;

        if (! empty($validated['tag_id'])) {
            $tag = WaChatTag::query()->where('is_active', true)->find($validated['tag_id']);
        }

        if ($tag === null && trim((string) ($validated['name'] ?? '')) !== '') {
            if (! $request->user()->can('whatsapp.manage')) {
                return response()->json(['success' => false, 'message' => 'Ask an admin to add a new tag; existing ones you can apply yourself.'], 403);
            }

            $name = WaChatTag::normaliseName($validated['name']);

            $tag = WaChatTag::query()->firstOrCreate(
                ['name' => $name],
                ['color' => WaChatTag::colourFor($name), 'created_by' => $request->user()->id],
            );
        }

        if ($tag === null) {
            return response()->json(['success' => false, 'message' => 'No tag given.'], 422);
        }

        $conversation->tags()->syncWithoutDetaching([$tag->id => ['assigned_by' => $request->user()->id]]);

        return response()->json(['success' => true, 'data' => $this->presentTags($conversation)]);
    }

    public function detach(Request $request, WaConversation $conversation, WaChatTag $tag): JsonResponse
    {
        $this->authorize('update', $conversation);

        $conversation->tags()->detach($tag->id);

        return response()->json(['success' => true, 'data' => $this->presentTags($conversation->fresh())]);
    }

    private function presentTags(WaConversation $conversation): array
    {
        return $conversation->tags
            ->map(fn (WaChatTag $tag) => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color])
            ->all();
    }
}
