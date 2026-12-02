<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMarketingTemplateRequest;
use App\Http\Requests\UpdateMarketingTemplateRequest;
use App\Models\LeadSegment;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Services\GeminiAssistantService;
use App\Services\MarketingSegmentRuleValidator;
use App\Support\MarketingHtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use RuntimeException;

/**
 * Template authoring.
 *
 * Gated on email_marketing.templates, which only admin and sales_manager hold:
 * a salesperson chooses a template, they never write one. The body is stored
 * already sanitised, so what a reviewer sees in the editor is what leaves the
 * mailbox — there is no second, render-time policy that could disagree.
 */
class MarketingTemplateController extends Controller
{
    public function __construct(
        private readonly MarketingHtmlSanitizer $sanitizer,
        private readonly GeminiAssistantService $assistant,
        private readonly MarketingSegmentRuleValidator $rules,
    ) {
    }

    /**
     * Draft, polish or re-subject template copy with Gemini. Nothing is written
     * to the database here: the author still reviews the fields and presses Save.
     */
    public function assist(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => 'required|in:generate,improve,subject',
            'brief' => ['nullable', 'required_if:mode,generate,subject', 'string', 'max:1000'],
            'tone' => 'nullable|in:professional,friendly,urgent,celebratory',
            'length' => 'nullable|in:short,standard,long',
            'segment_id' => 'nullable|integer',
            'subject' => 'nullable|string|max:255',
            'html_body' => ['nullable', 'required_if:mode,improve', 'string', 'max:120000'],
        ]);

        $audience = $this->audience($data['segment_id'] ?? null, $request->user());
        $length = $data['length'] ?? 'standard';

        try {
            if ($data['mode'] === 'subject') {
                $subjects = $this->assistant->subjectOptions($data['brief'], $data['subject'] ?? '');

                return response()->json([
                    'subject' => $subjects[0],
                    'subjects' => $subjects,
                    'html_body' => null,
                    'removed' => [],
                ]);
            }

            $copy = $data['mode'] === 'generate'
                ? $this->assistant->templateDraft($data['brief'], $data['tone'] ?? 'professional', $length, $audience)
                : $this->assistant->templateImprove($data['subject'] ?? '', $data['html_body'], $length, $audience);
        } catch (RuntimeException $e) {
            Log::warning('Marketing template AI assist failed', [
                'user_id' => $request->user()->id,
                'mode' => $data['mode'],
                'reason' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 503);
        }

        // Sanitised on the way back so the editor shows the exact markup that
        // will be mailed, the same promise the form makes about saving.
        $clean = $this->sanitizer->sanitize($copy['html_body']);

        return response()->json([
            'subject' => $copy['subject'],
            'subjects' => $copy['subjects'],
            'html_body' => $clean['html'],
            'removed' => $clean['removed'],
        ]);
    }

    /**
     * Turn a saved segment into a brief the assistant can write for. The rules
     * are read in words, never applied here — the segment's own resolver does
     * that when the mail actually goes out.
     */
    private function audience(?int $segmentId, User $user): string
    {
        if ($segmentId === null) {
            return '';
        }

        $segment = LeadSegment::query()->visibleTo($user)->find($segmentId);

        abort_unless($segment !== null, 403, 'That segment is not yours to use.');

        $name = trim($segment->name.($segment->description ? ' — '.$segment->description : ''));
        $rules = $this->rules->describe($segment->rules ?? []);

        return $rules === '' ? $name : $name.'. These leads match: '.$rules.'.';
    }

    public function index(Request $request): View|JsonResponse
    {
        $templates = MarketingTemplate::query()
            ->with('creator:id,name')
            ->withCount(['campaigns', 'recipients'])
            ->latest('id')
            ->get();

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'templates' => $templates->map(fn (MarketingTemplate $template) => $this->templatePayload($template))->values(),
                ],
            ]);
        }

        return view('marketing.templates.index', compact('templates'));
    }

    public function create(Request $request): View|JsonResponse
    {
        $template = new MarketingTemplate(['is_active' => true]);

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'data' => $this->templateFormData($template, $request->user()),
            ]);
        }

        return view('marketing.templates.create', [
            'template' => $template,
            'tags' => $this->tags(),
            'segments' => $this->visibleSegments($request->user()),
        ]);
    }

    public function store(StoreMarketingTemplateRequest $request): RedirectResponse|JsonResponse
    {
        $data = $request->validated();

        $template = MarketingTemplate::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'subject' => $data['subject'],
            'html_body' => $this->sanitizer->clean($data['html_body']),
            'followup_type' => $data['followup_type'] ?? null,
            'followup_event' => $data['followup_event'] ?? null,
            'is_active' => $request->boolean('is_active', true),
            'created_by' => $request->user()->id,
        ]);

        $flash = $this->removalWarning($data['html_body'], 'Template created.');

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'message' => $flash['success'] ?? $flash['warning'],
                'warning' => isset($flash['warning']),
                'data' => ['template' => $this->templatePayload($template)],
            ]);
        }

        return redirect()
            ->route('marketing.templates.edit', $template)
            ->with($flash);
    }

    public function edit(Request $request, MarketingTemplate $template): View|JsonResponse
    {
        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'data' => $this->templateFormData($template, $request->user()),
            ]);
        }

        return view('marketing.templates.edit', [
            'template' => $template,
            'tags' => $this->tags(),
            'segments' => $this->visibleSegments($request->user()),
        ]);
    }

    public function update(UpdateMarketingTemplateRequest $request, MarketingTemplate $template): RedirectResponse|JsonResponse
    {
        $data = $request->validated();

        $template->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'subject' => $data['subject'],
            'html_body' => $this->sanitizer->clean($data['html_body']),
            'followup_type' => $data['followup_type'] ?? null,
            'followup_event' => $data['followup_event'] ?? null,
            'is_active' => $request->boolean('is_active'),
        ]);

        $flash = $this->removalWarning($data['html_body'], 'Template saved.');

        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'message' => $flash['success'] ?? $flash['warning'],
                'warning' => isset($flash['warning']),
                'data' => ['template' => $this->templatePayload($template)],
            ]);
        }

        return back()->with($flash);
    }

    public function destroy(Request $request, MarketingTemplate $template): RedirectResponse|JsonResponse
    {
        $used = $template->campaigns()->count();

        if ($used > 0) {
            // Deleting would orphan the snapshots that past sends are still
            // reportable against, so the only safe "delete" is to deactivate.
            $template->update(['is_active' => false]);

            $message = sprintf(
                'That template is used by %d campaign(s), so it was deactivated instead of deleted. It stays out of the picker.',
                $used
            );

            if ($this->wantsJson($request)) {
                return response()->json([
                    'success' => true,
                    'warning' => true,
                    'message' => $message,
                    'data' => ['template' => $this->templatePayload($template)],
                ]);
            }

            return back()->with('warning', $message);
        }

        $template->delete();

        if ($this->wantsJson($request)) {
            return response()->json(['success' => true, 'message' => 'Template deleted.']);
        }

        return redirect()->route('marketing.templates.index')->with('success', 'Template deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function templatePayload(MarketingTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'description' => $template->description,
            'subject' => $template->subject,
            'html_body' => $template->html_body,
            'followup_event' => $template->followup_event,
            'followup_type' => $template->followup_type,
            'is_active' => (bool) $template->is_active,
            'campaigns_count' => (int) ($template->campaigns_count ?? $template->campaigns()->count()),
            'recipients_count' => (int) ($template->recipients_count ?? $template->recipients()->count()),
            'creator_name' => $template->creator?->name,
            'last_used_at' => $template->last_used_at?->toIso8601String(),
            'last_used_human' => $template->last_used_at?->diffForHumans(),
            'created_at' => $template->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function templateFormData(MarketingTemplate $template, User $user): array
    {
        return [
            'template' => $this->templatePayload($template),
            'tags' => $this->tags(),
            'events' => MarketingTemplate::EVENTS,
            'followup_types' => ['call', 'email', 'meeting', 'visit', 'other'],
            'segments' => $this->visibleSegments($user)->map(fn (LeadSegment $segment) => [
                'id' => $segment->id,
                'name' => $segment->name,
            ])->values(),
        ];
    }

    private function wantsJson(Request $request): bool
    {
        return $request->wantsJson() || $request->ajax();
    }

    /**
     * @return array<string, string>
     */
    private function removalWarning(string $submitted, string $successMessage): array
    {
        $removed = $this->sanitizer->sanitize($submitted)['removed'];

        if ($removed === []) {
            return ['success' => $successMessage];
        }

        return ['warning' => sprintf(
            '%s Mail clients strip what they cannot render, so these were removed from your body: %s.',
            $successMessage,
            implode(', ', $removed)
        )];
    }

    /**
     * @return list<string>
     */
    private function tags(): array
    {
        return app(\App\Services\MarketingTemplateRenderer::class)->availableTags();
    }

    /**
     * Segments this author may brief the writer with — the same visibility rule
     * the leads screen uses, so a teammate's private filter is never named here.
     *
     * @return \Illuminate\Support\Collection<int, LeadSegment>
     */
    private function visibleSegments(User $user): \Illuminate\Support\Collection
    {
        return LeadSegment::query()->visibleTo($user)->orderBy('name')->get(['id', 'name']);
    }
}
