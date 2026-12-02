<?php

namespace App\Http\Controllers\Admin;

use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Support\FrameDisplayPayload;
use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Recognition\Models\RecognitionAward;
use App\Gamification\Recognition\Services\RecognitionAwardService;
use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Recognition queue: recommendations in, temporary frames out.
 *
 * The state machine lives in RecognitionAwardService — including "you cannot
 * approve your own recommendation" — so this screen only decides who may reach
 * which transition.
 */
class RecognitionController extends Controller
{
    use AuthorizesByPermission;

    public function __construct(private readonly RecognitionAwardService $awards)
    {
    }

    public function index(Request $request)
    {
        $this->authorizePermission('recognitions.view');

        $status = (string) $request->query('status', '');
        $type = (string) $request->query('type', '');

        $canRecommend = $request->user()->can('recognitions.recommend');
        $staff = $canRecommend
            ? User::query()->active()->where('id', '!=', $request->user()->id)->orderBy('name')->limit(500)->get(['id', 'name', 'department', 'designation'])
            : collect();
        $periods = $canRecommend
            ? PerformancePeriod::query()->orderByDesc('starts_at')->limit(24)->get(['id', 'period_key', 'type', 'status'])
            : collect();

        $awards = RecognitionAward::query()
            ->with(['user:id,name,email,department,designation', 'recommender:id,name', 'approver:id,name', 'period:id,period_key,type,status'])
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($type !== '', fn ($q) => $q->where('type', $type))
            ->latest('recommended_at')
            ->latest('awarded_at')
            ->paginate(25)
            ->withQueryString();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'awards' => $awards->getCollection()->map(fn (RecognitionAward $award) => $this->awardJson($award))->all(),
                'pending' => RecognitionAward::query()->where('status', RecognitionAward::STATUS_RECOMMENDED)->count(),
                'status' => $status,
                'type' => $type,
                'types' => array_keys((array) config('gamification.recognition_frames', [])),
                'staff' => $staff->map(fn (User $person) => [
                    'id' => (int) $person->id,
                    'name' => $person->name,
                    'department' => $person->department,
                    'designation' => $person->designation,
                ])->all(),
                'periods' => $periods->map(fn (PerformancePeriod $period) => [
                    'id' => (int) $period->id,
                    'periodKey' => $period->period_key,
                    'type' => $period->type,
                    'status' => $period->status,
                ])->all(),
                'page' => [
                    'current' => $awards->currentPage(),
                    'last' => $awards->lastPage(),
                    'total' => $awards->total(),
                ],
            ]]);
        }

        return view('admin.gamification.recognitions.index', [
            'awards' => $awards,
            'status' => $status,
            'type' => $type,
            'pending' => RecognitionAward::query()->where('status', RecognitionAward::STATUS_RECOMMENDED)->count(),
            'types' => array_keys((array) config('gamification.recognition_frames', [])),
            'staff' => $staff,
            'periods' => $periods,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function awardJson(RecognitionAward $award): array
    {
        return [
            'id' => (int) $award->id,
            'type' => $award->type,
            'status' => $award->status,
            'rank' => $award->rank === null ? null : (int) $award->rank,
            'reason' => $award->reason,
            'startsAt' => $award->starts_at?->toIso8601String(),
            'expiresAt' => $award->expires_at?->toIso8601String(),
            'awardedAt' => $award->awarded_at?->toIso8601String(),
            'revokedAt' => $award->revoked_at?->toIso8601String(),
            'revocationReason' => $award->revocation_reason,
            'user' => $award->user ? [
                'id' => (int) $award->user->id,
                'name' => $award->user->name,
                'email' => $award->user->email,
                'department' => $award->user->department,
                'designation' => $award->user->designation,
            ] : null,
            'recommender' => $award->recommender?->name,
            'approver' => $award->approver?->name,
            'period' => $award->period ? [
                'id' => (int) $award->period->id,
                'periodKey' => $award->period->period_key,
                'type' => $award->period->type,
                'status' => $award->period->status,
            ] : null,
        ];
    }

    public function store(Request $request)
    {
        $this->authorizePermission('recognitions.recommend');

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'type' => ['required', Rule::in(array_keys((array) config('gamification.recognition_frames', [])))],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'period_id' => ['nullable', 'integer', 'exists:performance_periods,id'],
        ]);

        $award = $this->awards->recommend(
            $request->user(),
            User::query()->findOrFail($data['user_id']),
            $data['type'],
            $data['reason'],
            ['period_id' => $data['period_id'] ?? null],
        );

        $message = "Recommendation for {$award->user->name} is queued for another approver to review.";

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'award' => $this->awardJson($award)]);
        }

        return back()->with('success', $message);
    }

    public function show(Request $request, RecognitionAward $award)
    {
        $this->authorizePermission('recognitions.view');

        $award->loadMissing([
            'user:id,name,email,department,designation',
            'recommender:id,name',
            'approver:id,name',
            'period:id,period_key,type,status',
        ]);

        $frames = EmployeeUnlockedFrame::query()
            ->with('frame')
            ->where('source_type', 'recognition_award')
            ->where('source_id', (string) $award->id)
            ->orderByDesc('unlocked_at')
            ->get();

        $audits = AuditLog::query()
            ->where('module', 'gamification.recognition')
            ->where('record_id', $award->id)
            ->with('user:id,name')
            ->latest()
            ->limit(25)
            ->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'award' => $this->awardJson($award),
                'frames' => $frames->map(fn (EmployeeUnlockedFrame $unlock) => [
                    'id' => (int) $unlock->id,
                    'isPermanent' => (bool) $unlock->is_permanent,
                    'unlockedAt' => $unlock->unlocked_at?->toIso8601String(),
                    'expiresAt' => $unlock->expires_at?->toIso8601String(),
                    'revokedAt' => $unlock->revoked_at?->toIso8601String(),
                    'frame' => $unlock->frame ? [
                        'id' => (int) $unlock->frame->id,
                        'name' => $unlock->frame->name,
                        'rarityLabel' => $unlock->frame->rarityLabel(),
                        'preview' => FrameDisplayPayload::fromFrame($unlock->frame),
                    ] : null,
                ])->all(),
                'audits' => $audits->map(fn (AuditLog $log) => [
                    'id' => (int) $log->id,
                    'action' => $log->action,
                    'user' => $log->user?->name,
                    'at' => $log->created_at?->toIso8601String(),
                ])->all(),
            ]]);
        }

        return view('admin.gamification.recognitions.show', [
            'award' => $award,
            'frames' => $frames,
            'audits' => $audits,
        ]);
    }

    public function approve(Request $request, RecognitionAward $award)
    {
        $this->authorizePermission('recognitions.manage');

        $this->awards->approve($award, $request->user());
        $message = 'Recommendation approved. Award it to issue the temporary frame.';

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'award' => $this->awardJson($award->refresh())]);
        }

        return back()->with('success', $message);
    }

    public function award(Request $request, RecognitionAward $award)
    {
        $this->authorizePermission('recognitions.manage');

        $this->awards->award($award, $request->user());
        $award->refresh();
        $message = "Recognition awarded until {$award->expires_at->format('d M Y')}.";

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'award' => $this->awardJson($award)]);
        }

        return back()->with('success', $message);
    }

    public function reject(Request $request, RecognitionAward $award)
    {
        $this->authorizePermission('recognitions.manage');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->awards->reject($award, $request->user(), $data['reason']);
        $message = 'Recommendation rejected and written up with your reason.';

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'award' => $this->awardJson($award->refresh())]);
        }

        return back()->with('success', $message);
    }

    public function revoke(Request $request, RecognitionAward $award)
    {
        $this->authorizePermission('recognitions.manage');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->awards->revoke($award, $request->user(), $data['reason']);
        $message = 'Recognition revoked; the temporary frame went with it.';

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'award' => $this->awardJson($award->refresh())]);
        }

        return back()->with('success', $message);
    }
}
