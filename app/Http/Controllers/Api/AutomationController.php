<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAutomationRequest;
use App\Models\Automation;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepLog;
use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\WaTemplate;
use App\Services\AutomationService;
use App\Services\MarketingAudienceResolver;
use App\Support\AutomationHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * The automations screen: rules, their runs, and one lead's history.
 *
 * Nothing here can make a send happen. The engine's only transport is the
 * `automation:run` tick, so this surface edits a definition and reports what the
 * definition has done — which is the same separation the campaign screens keep,
 * and the reason a rule can be switched off from the database in an emergency
 * without anyone having to find the browser tab that made it.
 */
class AutomationController extends Controller
{
    public function __construct(
        private readonly AutomationService $automations,
        private readonly MarketingAudienceResolver $resolver,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $rules = Automation::query()
            ->visibleTo($user)
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
            ->when($request->filled('trigger'), fn ($q) => $q->where('trigger', (string) $request->query('trigger')))
            ->with('creator:id,name')
            ->withCount(['enrollments'])
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $rules->through(fn (Automation $a) => $this->present($a));

        return response()->json([
            'success' => true,
            'data' => $rules,
            'engine' => [
                'enabled' => (bool) config('automation.enabled', false),
                'email_enabled' => (bool) config('marketing.enabled', false),
                'whatsapp_enabled' => (bool) config('whatsapp.enabled', false),
            ],
            'triggers' => Automation::TRIGGERS,
            'statuses' => [
                Automation::STATUS_DRAFT,
                Automation::STATUS_ACTIVE,
                Automation::STATUS_PAUSED,
                Automation::STATUS_ARCHIVED,
            ],
        ]);
    }

    /**
     * Everything the editor needs to draw a form without inventing its own
     * vocabulary: the closed step list, the condition fields, the templates a
     * rule may name, and the limits a save will be held to.
     */
    public function meta(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'triggers' => Automation::TRIGGERS,
                'trigger_config_fields' => [
                    Automation::TRIGGER_LEAD_STATUS_CHANGED => ['from', 'to'],
                    Automation::TRIGGER_FOLLOWUP_COMPLETED => ['followup_type'],
                    Automation::TRIGGER_LEAD_CREATED => [],
                ],
                'entry_rules' => Automation::ENTRY_RULES,
                'followup_types' => Automation::FOLLOWUP_TYPES,
                'step_types' => Automation::STEP_TYPES,
                'conditions' => (array) config('automation.condition_fields', []),
                'email_templates' => MarketingTemplate::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name', 'subject']),
                'whatsapp_templates' => WaTemplate::query()
                    ->orderBy('name')
                    ->get(['id', 'name']),
                'segments' => LeadSegment::query()
                    ->visibleTo($request->user())
                    ->orderBy('name')
                    ->get(['id', 'name', 'is_shared', 'last_count']),
                'limits' => [
                    'max_steps' => (int) config('automation.max_steps', 12),
                    'max_wait_hours' => (int) config('automation.max_wait_hours', 2160),
                    'contact_cap' => (int) config('automation.contact_cap', 0),
                    'contact_cap_days' => (int) config('automation.contact_cap_days', 7),
                ],
            ],
        ]);
    }

    public function store(StoreAutomationRequest $request): JsonResponse
    {
        $rule = Automation::create($request->automationPayload() + [
            'created_by' => $request->user()->id,
            'status' => (string) $request->input('status', Automation::STATUS_DRAFT),
        ]);

        return response()->json([
            'success' => true,
            'message' => $rule->isActive()
                ? 'The rule is live. Its first step runs on the next tick.'
                : 'Saved as a draft. Nothing sends until you turn it on.',
            'data' => $this->present($rule->load('creator:id,name')),
        ], 201);
    }

    public function show(Request $request, Automation $automation): JsonResponse
    {
        $this->authorizeRule($request, $automation, 'automations.view');

        return response()->json([
            'success' => true,
            'data' => $this->present($automation->load('creator:id,name')) + [
                'steps' => (array) $automation->steps,
                'audience' => (array) $automation->audience,
                'description' => $automation->description,
                'paused_reason' => $automation->paused_reason,
            ],
        ]);
    }

    public function update(StoreAutomationRequest $request, Automation $automation): JsonResponse
    {
        $this->authorizeRule($request, $automation, 'automations.edit');

        $automation->fill($request->automationPayload())->save();

        return response()->json([
            'success' => true,
            'message' => 'Rule saved. Leads already inside a run keep the steps they were given.',
            'data' => $this->present($automation->fresh()->load('creator:id,name')),
        ]);
    }

    /**
     * How many leads this audience reaches for the person saving the rule.
     *
     * Resolved through the same query a send uses, so the number on the form is
     * the number the tick can act on — and never a team-wide total the actor
     * could not mail.
     */
    public function estimate(Request $request): JsonResponse
    {
        $audience = [
            'segment_ids' => array_values(array_filter(array_map('intval', (array) $request->input('segment_ids', [])))),
            'exclude_segment_ids' => array_values(array_filter(array_map('intval', (array) $request->input('exclude_segment_ids', [])))),
            'filters' => array_intersect_key((array) $request->input('filters', []), array_flip(['search', 'status', 'source', 'assigned_to'])),
        ];

        try {
            $this->resolver->assertSegmentsUsable($audience['segment_ids'], $request->user());
            $this->resolver->assertSegmentsUsable($audience['exclude_segment_ids'], $request->user());

            $count = $this->resolver->count($audience, $request->user());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage() ?: 'That audience is not yours to use.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => ['leads' => $count],
        ]);
    }

    public function activate(Request $request, Automation $automation): JsonResponse
    {
        $this->authorizeRule($request, $automation, 'automations.edit');

        if ((array) $automation->steps === []) {
            return response()->json(['success' => false, 'message' => 'Add at least one step before turning this on.'], 422);
        }

        $automation->forceFill([
            'status' => Automation::STATUS_ACTIVE,
            'paused_reason' => null,
        ])->save();

        $off = array_values(array_filter([
            ! config('automation.enabled') ? 'AUTOMATION_ENABLED' : null,
            ! config('marketing.enabled') && in_array('email', Automation::channelsOf((array) $automation->steps), true) ? 'MARKETING_ENABLED' : null,
            ! config('whatsapp.enabled') && in_array('whatsapp', Automation::channelsOf((array) $automation->steps), true) ? 'WA_ENABLED' : null,
        ]));

        return response()->json([
            'success' => true,
            'message' => $off === []
                ? 'The rule is live.'
                : 'The rule is on, but steps will wait while '.implode(' and ', $off).' stay off.',
            'data' => $this->present($automation->load('creator:id,name')),
        ]);
    }

    public function pause(Request $request, Automation $automation): JsonResponse
    {
        $this->authorizeRule($request, $automation, 'automations.pause');

        $automation->markPaused((string) ($request->input('reason') ?: 'Paused by '.($request->user()->name ?? 'a manager').'.'));

        return response()->json([
            'success' => true,
            'message' => 'Paused. Leads mid-run stop here and the ones already queued still go out.',
            'data' => $this->present($automation->fresh()),
        ]);
    }

    public function archive(Request $request, Automation $automation): JsonResponse
    {
        $this->authorizeRule($request, $automation, 'automations.pause');

        $automation->forceFill(['status' => Automation::STATUS_ARCHIVED])->save();
        $this->stopRuns($automation);

        return response()->json([
            'success' => true,
            'message' => 'Archived. Nothing is waiting on this rule any more.',
            'data' => $this->present($automation->fresh()),
        ]);
    }

    /**
     * Deleting keeps the step logs' automation_id pointing at nothing, so an
     * archived rule is the normal ending and this is the exception — the row a
     * manager is sure was never worth having.
     */
    public function destroy(Request $request, Automation $automation): JsonResponse
    {
        $this->authorizeRule($request, $automation, 'automations.delete');

        $this->stopRuns($automation);
        $automation->delete();

        return response()->json(['success' => true, 'message' => 'The rule was deleted.']);
    }

    public function runs(Request $request, Automation $automation): JsonResponse
    {
        $this->authorizeRule($request, $automation, 'automations.view');

        $runs = AutomationEnrollment::query()
            ->where('automation_id', $automation->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
            ->with(['lead:id,name,company,status,phone,email', 'logs' => fn ($q) => $q->latest('id')->limit(1)])
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $runs->through(fn (AutomationEnrollment $e) => [
            'id' => $e->id,
            'lead' => $e->lead ? ['id' => $e->lead->id, 'name' => $e->lead->name, 'company' => $e->lead->company, 'status' => $e->lead->status] : null,
            'step_index' => $e->step_index,
            'step_count' => $automation->stepCount(),
            'status' => $e->status,
            'status_words' => AutomationEnrollment::stopWords($e->stop_reason) ?: ucfirst($e->status),
            'due_at' => $e->due_at?->toIso8601String(),
            'started_at' => $e->started_at?->toIso8601String(),
            'finished_at' => $e->finished_at?->toIso8601String(),
            'attempts' => $e->attempts,
            'last_error' => $e->last_error,
        ]);

        return response()->json(['success' => true, 'data' => $runs]);
    }

    /**
     * What the machines did to this one contact, newest first. Read through the
     * lead's own policy so a rule's history cannot widen who may see a lead.
     */
    public function leadTimeline(Request $request, Lead $lead): JsonResponse
    {
        $this->authorize('view', $lead);

        $logs = AutomationStepLog::query()
            ->where('lead_id', $lead->id)
            ->with('enrollment:id,automation_id,status,step_index,stop_reason')
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'logs' => $logs->map(fn (AutomationStepLog $log) => [
                    'id' => $log->id,
                    'automation_id' => $log->automation_id,
                    'step_index' => $log->step_index,
                    'action' => $log->action,
                    'channel' => $log->channel,
                    'outcome' => $log->outcome,
                    'reason' => $log->reason,
                    'created_at' => $log->created_at?->toIso8601String(),
                ]),
                'suppressed' => [
                    'email' => MarketingSuppression::isSuppressed($lead->email),
                    'whatsapp' => MarketingSuppression::isPhoneSuppressed($lead->phone),
                ],
            ],
        ]);
    }

    /**
     * The engine's own read-out, for the reason `automation:status` exists: "the
     * rule is on and nothing happened" has five causes and every one of them is
     * infrastructure. No lead data — the numbers describe the machine.
     */
    public function health(): JsonResponse
    {
        if (! Schema::hasTable('automations')) {
            return response()->json([
                'success' => false,
                'message' => 'The automation tables do not exist on this database. Run: php artisan migrate',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'data' => AutomationHealth::snapshot(),
        ]);
    }

    private function authorizeRule(Request $request, Automation $automation, string $permission): void
    {
        abort_unless($request->user()->can($permission), 403, 'You cannot manage automations.');
        abort_unless($automation->visibleTo($request->user()), 403, 'That rule is not yours to open.');
    }

    private function stopRuns(Automation $automation): void
    {
        AutomationEnrollment::query()
            ->where('automation_id', $automation->id)
            ->whereIn('status', [AutomationEnrollment::STATUS_PENDING, AutomationEnrollment::STATUS_RUNNING])
            ->get()
            ->each(fn (AutomationEnrollment $e) => $e->markStopped(AutomationEnrollment::STOP_RULE_PAUSED));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Automation $automation): array
    {
        $channels = Automation::channelsOf((array) $automation->steps);

        return [
            'id' => $automation->id,
            'name' => $automation->name,
            'status' => $automation->status,
            'trigger' => $automation->trigger,
            'trigger_config' => (object) $automation->trigger_config,
            'entry_rule' => $automation->entry_rule,
            'rejoin_after_days' => $automation->entry_rule === Automation::ENTRY_REJOIN ? $automation->rejoin_after_days : null,
            'step_count' => $automation->stepCount(),
            'channels' => $channels,
            'created_by' => $automation->created_by,
            'creator' => $automation->creator?->name,
            'last_run_at' => $automation->last_run_at?->toIso8601String(),
            'created_at' => $automation->created_at?->toIso8601String(),
            'counters' => $this->counters($automation),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function counters(Automation $automation): array
    {
        $base = AutomationEnrollment::query()->where('automation_id', $automation->id);

        return [
            'waiting' => (int) (clone $base)->whereIn('status', [AutomationEnrollment::STATUS_PENDING, AutomationEnrollment::STATUS_RUNNING])->count(),
            'completed' => (int) (clone $base)->where('status', AutomationEnrollment::STATUS_COMPLETED)->count(),
            'stopped' => (int) (clone $base)->where('status', AutomationEnrollment::STATUS_STOPPED)->count(),
            'failed' => (int) (clone $base)->where('status', AutomationEnrollment::STATUS_FAILED)->count(),
            'contacted' => AutomationStepLog::query()
                ->where('automation_id', $automation->id)
                ->whereIn('outcome', [AutomationStepLog::OUTCOME_QUEUED, AutomationStepLog::OUTCOME_DONE])
                ->count(),
        ];
    }
}
