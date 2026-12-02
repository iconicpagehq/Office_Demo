<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\WaConversation;
use App\Models\WaTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The message library: what the settings screen edits, what the composer expands
 * on a `/shortcut`, and what a campaign sends.
 *
 * One table for all three because they are the same object seen from three
 * screens — splitting "quick reply" from "template" would give the office two
 * libraries of boilerplate that drift apart, and the drift shows up as two
 * different price emails going out on the same day.
 *
 * Authoring needs `whatsapp.templates` rather than `whatsapp.send`: writing a
 * sentence that a hundred people will paste is a different act from sending one.
 */
class WaTemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaTemplate::class);

        $filters = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(WaTemplate::CATEGORIES))],
            'state' => ['nullable', 'in:any,active,inactive'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $query = WaTemplate::query()->with('creator:id,name');

        if (($category = $filters['category'] ?? null) !== null) {
            $query->where('category', $category);
        }

        match ($filters['state'] ?? 'any') {
            'active' => $query->where('is_active', true),
            'inactive' => $query->where('is_active', false),
            default => $query,
        };

        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim((string) $filters['q'])).'%';
            $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('body', 'like', $like));
        }

        $templates = $query->orderBy('name')->get()->map(fn (WaTemplate $t) => $this->present($t));

        return response()->json([
            'success' => true,
            'data' => [
                'templates' => $templates,
                'categories' => WaTemplate::CATEGORIES,
                'variables' => WaTemplate::VARIABLES,
            ],
        ]);
    }

    /**
     * The composer's slash palette.
     *
     * Only shortcuts that are active and only the placeholder-free answer set the
     * sender can see: a palette that offers a snippet the server would then refuse
     * to render is a dead button with a nice icon.
     */
    public function shortcuts(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaTemplate::class);

        $templates = WaTemplate::query()
            ->where('is_active', true)
            ->whereNotNull('shortcut')
            ->orderBy('shortcut')
            ->get(['id', 'name', 'shortcut', 'body', 'category']);

        return response()->json([
            'success' => true,
            'data' => $templates->map(fn (WaTemplate $t) => [
                'id' => $t->id,
                'shortcut' => $t->shortcut,
                'name' => $t->name,
                'category' => $t->category,
                'body' => $t->body,
                'variables' => $t->usedVariables(),
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', WaTemplate::class);

        $validated = $this->validateBody($request);
        $shortcut = WaTemplate::normaliseShortcut($validated['shortcut'] ?? null);

        if ($shortcut !== null && WaTemplate::query()->where('shortcut', $shortcut)->exists()) {
            return response()->json(['success' => false, 'message' => "Another snippet already answers /{$shortcut}."], 422);
        }

        $template = WaTemplate::create([
            'name' => Str::limit(trim($validated['name']), 120, ''),
            'body' => $this->cleanBody($validated['body']),
            'category' => $validated['category'] ?? 'general',
            'shortcut' => $shortcut,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'data' => $this->present($template)], 201);
    }

    public function update(Request $request, WaTemplate $template): JsonResponse
    {
        $this->authorize('update', $template);

        $validated = $this->validateBody($request, $template);
        $shortcut = WaTemplate::normaliseShortcut($validated['shortcut'] ?? null);

        if ($shortcut !== null && WaTemplate::query()->where('shortcut', $shortcut)->whereKeyNot($template->id)->exists()) {
            return response()->json(['success' => false, 'message' => "Another snippet already answers /{$shortcut}."], 422);
        }

        $template->forceFill([
            'name' => Str::limit(trim($validated['name']), 120, ''),
            'body' => $this->cleanBody($validated['body']),
            'category' => $validated['category'] ?? $template->category ?? 'general',
            'shortcut' => $shortcut,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $template->is_active,
            'updated_by' => $request->user()->id,
        ])->save();

        return response()->json(['success' => true, 'data' => $this->present($template->fresh())]);
    }

    public function destroy(Request $request, WaTemplate $template): JsonResponse
    {
        $this->authorize('delete', $template);

        if ($template->campaigns()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'A campaign has already sent this wording. Deactivate it instead of deleting, so the sent log still explains itself.',
            ], 409);
        }

        $template->delete();

        return response()->json(['success' => true, 'message' => 'Snippet removed.']);
    }

    /**
     * Render against a real record and report what is still blank.
     *
     * Preview exists so a manager sees "{{company}}" before a hundred leads do.
     * Nothing here is sent and nothing is invented: a placeholder the CRM cannot
     * answer comes back listed, not filled with a plausible something.
     */
    public function preview(Request $request, WaTemplate $template): JsonResponse
    {
        $this->authorize('view', $template);

        $validated = $request->validate([
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'conversation_id' => ['nullable', 'integer', 'exists:wa_conversations,id'],
        ]);

        $lead = isset($validated['lead_id'])
            ? Lead::query()->applyDataScope($request->user(), 'leads')->find($validated['lead_id'])
            : null;

        $conversation = isset($validated['conversation_id'])
            ? WaConversation::query()->visibleTo($request->user())->find($validated['conversation_id'])
            : null;

        $context = WaTemplate::contextFor($lead, $conversation, $request->user());

        return response()->json([
            'success' => true,
            'data' => [
                'body' => $template->render($context),
                'context' => $context,
                'unresolved' => $template->unresolved($context),
                'usable' => $lead !== null || $conversation !== null,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateBody(Request $request, ?WaTemplate $template = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'min:2', 'max:2000'],
            'category' => ['nullable', Rule::in(array_keys(WaTemplate::CATEGORIES))],
            'shortcut' => ['nullable', 'string', 'max:40', Rule::unique('wa_templates', 'shortcut')->ignore($template?->id)],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * Newlines are meaningful in WhatsApp; leading and trailing space is not.
     */
    private function cleanBody(string $body): string
    {
        $lines = preg_split('/\R/', trim($body)) ?: [];

        return Str::limit(implode("\n", array_map(static fn (string $l): string => rtrim($l), $lines)), 2000, '');
    }

    private function present(WaTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'body' => $template->body,
            'category' => $template->category,
            'category_label' => WaTemplate::categoryLabel($template->category),
            'shortcut' => $template->shortcut,
            'is_active' => (bool) $template->is_active,
            'variables' => $template->usedVariables(),
            'created_by' => $template->creator?->name,
            'campaigns' => $template->relationLoaded('campaigns') ? $template->campaigns->count() : null,
            'created_at' => optional($template->created_at)->toIso8601String(),
            'updated_at' => optional($template->updated_at)->toIso8601String(),
        ];
    }
}
