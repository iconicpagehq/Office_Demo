<?php

namespace App\Http\Controllers\Admin;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Models\FrameUnlockEvent;
use App\Gamification\Frames\Services\FrameCriteriaEvaluator;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Gamification\Frames\Support\FrameDisplayPayload;
use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\AvatarFrameRequest;
use App\Models\AuditLog;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Frame definitions, ownership and awards.
 *
 * A frame row is a rule that changes what every employee's avatar looks like, so
 * the destructive paths are deliberately narrow: a frame that anybody owns can be
 * disabled but not deleted, and both awarding and revoking require a reason that
 * goes into the audit trail.
 */
class FrameController extends Controller
{
    use AuthorizesByPermission;

    public function __construct(private readonly FrameUnlockEngine $unlocks)
    {
    }

    public function index(Request $request)
    {
        $this->authorizePermission('avatar_frames.view');

        $filters = [
            'q' => trim((string) $request->query('q')),
            'category' => (string) $request->query('category', ''),
            'rarity' => (string) $request->query('rarity', ''),
            'status' => (string) $request->query('status', ''),
        ];

        $frames = AvatarFrame::query()
            ->withCount([
                'unlocks',
                'unlocks as active_owners_count' => fn ($q) => $q->whereNull('revoked_at')
                    ->where(fn ($inner) => $inner->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            ])
            ->when($filters['q'] !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('name', 'like', '%'.$filters['q'].'%')
                ->orWhere('slug', 'like', '%'.$filters['q'].'%')))
            ->when($filters['category'] !== '', fn ($q) => $q->where('category', $filters['category']))
            ->when($filters['rarity'] !== '', fn ($q) => $q->where('rarity', $filters['rarity']))
            ->when($filters['status'] === 'active', fn ($q) => $q->where('is_active', true))
            ->when($filters['status'] === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(24)
            ->withQueryString();

        $totals = [
            'frames' => AvatarFrame::query()->count(),
            'active' => AvatarFrame::query()->where('is_active', true)->count(),
            'owners' => EmployeeUnlockedFrame::query()->whereNull('revoked_at')->distinct('user_id')->count('user_id'),
        ];

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'frames' => $frames->getCollection()->map(fn (AvatarFrame $frame) => $this->frameJson($frame))->all(),
                'totals' => $totals,
                'filters' => $filters,
                'page' => [
                    'current' => $frames->currentPage(),
                    'last' => $frames->lastPage(),
                    'total' => $frames->total(),
                    'perPage' => $frames->perPage(),
                ],
            ]]);
        }

        return view('admin.gamification.frames.index', [
            'frames' => $frames,
            'filters' => $filters,
            'totals' => $totals,
        ]);
    }

    /**
     * The form's option lists, straight from the engine's own allowlists so the
     * client can never offer a value the evaluator would reject.
     */
    public function options(Request $request)
    {
        $this->authorizePermission('avatar_frames.view');

        return response()->json(['success' => true, 'data' => [
            'rarities' => AvatarFrame::RARITIES,
            'categories' => AvatarFrame::CATEGORIES,
            'visibilities' => AvatarFrame::VISIBILITIES,
            'presets' => (array) config('gamification.visual_presets', []),
            'effects' => array_values((array) config('gamification.effects', [])),
            'rarityColors' => (object) config('gamification.rarity_colors', []),
            'unlockTypes' => ['default', 'criteria', 'achievement', 'career', 'recognition', 'event', 'exclusive', 'manual'],
            'criteriaTypes' => FrameCriteriaEvaluator::CRITERIA_TYPES,
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function frameJson(AvatarFrame $frame): array
    {
        return [
            'id' => (int) $frame->id,
            'name' => $frame->name,
            'slug' => $frame->slug,
            'description' => $frame->description,
            'rarity' => $frame->rarity,
            'rarityLabel' => $frame->rarityLabel(),
            'category' => $frame->category,
            'visibility' => $frame->visibility,
            'unlockType' => $frame->unlock_type,
            'unlockConditions' => $frame->unlock_conditions,
            'rulesVersion' => (int) $frame->rules_version,
            'isPermanent' => (bool) $frame->is_permanent,
            'isDefault' => (bool) $frame->is_default,
            'isActive' => (bool) $frame->is_active,
            'durationDays' => $frame->duration_days,
            'startsAt' => $frame->starts_at?->toDateString(),
            'expiresAt' => $frame->expires_at?->toDateString(),
            'sortOrder' => (int) $frame->sort_order,
            'ownersCount' => $frame->unlocks_count ?? null,
            'activeOwnersCount' => $frame->active_owners_count ?? null,
            'preview' => FrameDisplayPayload::fromFrame($frame),
        ];
    }

    public function create()
    {
        $this->authorizePermission('avatar_frames.create');

        return view('admin.gamification.frames.form', [
            'frame' => new AvatarFrame([
                'rarity' => 'gold',
                'category' => 'event',
                'visual_preset' => 'event',
                'unlock_type' => 'criteria',
                'rules_version' => 1,
                'visibility' => 'public',
                'effect_config' => ['glow'],
                'unlock_conditions' => ['type' => 'verified_task_count', 'count' => 10],
                'is_active' => true,
                'is_permanent' => true,
                'sort_order' => 100,
            ]),
        ]);
    }

    public function store(AvatarFrameRequest $request)
    {
        $this->authorizePermission('avatar_frames.create');

        $attributes = $request->frameAttributes();
        $attributes['asset_path'] = $this->storeArtwork($request, $attributes['slug']);

        $frame = AvatarFrame::create($attributes);

        $this->audit('frame.created', $frame);
        $this->invalidateOwners($frame);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => "Frame '{$frame->name}' created.", 'frame' => $this->frameJson($frame)]);
        }

        return redirect()->route('admin.gamification.frames.show', $frame)
            ->with('success', "Frame '{$frame->name}' created.");
    }

    public function show(Request $request, AvatarFrame $avatarFrame)
    {
        $this->authorizePermission('avatar_frames.view');

        $unlocks = $avatarFrame->unlocks()
            ->with(['user:id,name,email,department,designation', 'revoker:id,name'])
            ->latest('unlocked_at')
            ->paginate(20);

        $canAward = $request->user()->can('avatar_frames.award')
            || $request->user()->can('avatar_frames.revoke');

        $staff = $canAward
            ? User::query()->active()->orderBy('name')->limit(500)->get(['id', 'name', 'department', 'designation'])
            : collect();
        $events = FrameUnlockEvent::query()
            ->where('avatar_frame_id', $avatarFrame->id)
            ->with('user:id,name')
            ->latest('processed_at')
            ->limit(25)
            ->get();
        $audits = AuditLog::query()
            ->where('module', 'gamification.frames')
            ->where('record_id', $avatarFrame->id)
            ->with('user:id,name')
            ->latest()
            ->limit(25)
            ->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'frame' => $this->frameJson($avatarFrame),
                'unlocks' => $unlocks->getCollection()->map(fn (EmployeeUnlockedFrame $unlock) => [
                    'id' => (int) $unlock->id,
                    'user' => $unlock->user ? [
                        'id' => (int) $unlock->user->id,
                        'name' => $unlock->user->name,
                        'email' => $unlock->user->email,
                        'department' => $unlock->user->department,
                        'designation' => $unlock->user->designation,
                    ] : null,
                    'isPermanent' => (bool) $unlock->is_permanent,
                    'source' => $unlock->unlock_source,
                    'unlockedAt' => $unlock->unlocked_at?->toIso8601String(),
                    'expiresAt' => $unlock->expires_at?->toIso8601String(),
                    'revokedAt' => $unlock->revoked_at?->toIso8601String(),
                    'revokedBy' => $unlock->revoker?->name,
                    'revocationReason' => $unlock->revocation_reason,
                    'grantReason' => $unlock->grant_reason,
                ])->all(),
                'events' => $events->map(fn (FrameUnlockEvent $event) => [
                    'id' => (int) $event->id,
                    'user' => $event->user?->name,
                    'trigger' => $event->trigger_type,
                    'status' => $event->status,
                    'error' => $event->error_message,
                    'at' => $event->processed_at?->toIso8601String(),
                ])->all(),
                'audits' => $audits->map(fn (AuditLog $log) => [
                    'id' => (int) $log->id,
                    'action' => $log->action,
                    'user' => $log->user?->name,
                    'at' => $log->created_at?->toIso8601String(),
                ])->all(),
                'staff' => $staff->map(fn (User $person) => [
                    'id' => (int) $person->id,
                    'name' => $person->name,
                    'department' => $person->department,
                    'designation' => $person->designation,
                ])->all(),
                'canAward' => $canAward,
                'page' => [
                    'current' => $unlocks->currentPage(),
                    'last' => $unlocks->lastPage(),
                    'total' => $unlocks->total(),
                ],
            ]]);
        }

        return view('admin.gamification.frames.show', [
            'frame' => $avatarFrame,
            'unlocks' => $unlocks,
            'staff' => $staff,
            'events' => $events,
            'audits' => $audits,
            'criteriaTypes' => FrameCriteriaEvaluator::CRITERIA_TYPES,
        ]);
    }

    public function edit(AvatarFrame $avatarFrame)
    {
        $this->authorizePermission('avatar_frames.edit');

        return view('admin.gamification.frames.form', ['frame' => $avatarFrame]);
    }

    public function update(AvatarFrameRequest $request, AvatarFrame $avatarFrame)
    {
        $this->authorizePermission('avatar_frames.edit');

        $attributes = $request->frameAttributes();
        $previousRules = (int) $avatarFrame->rules_version;
        $before = $avatarFrame->only(['name', 'rarity', 'category', 'visual_preset', 'unlock_type', 'unlock_conditions', 'rules_version', 'is_active', 'is_permanent', 'visibility']);

        if ($request->hasFile('artwork')) {
            if ($avatarFrame->asset_path) {
                Storage::disk('public')->delete($avatarFrame->asset_path);
            }
            $attributes['asset_path'] = $this->storeArtwork($request, $avatarFrame->slug);
        } else {
            unset($attributes['asset_path']);
        }

        $avatarFrame->update($attributes);

        $this->audit('frame.updated', $avatarFrame, $before);
        // A criteria or colour change has to reach people who already own the frame.
        $this->invalidateOwners($avatarFrame);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $previousRules !== (int) $avatarFrame->rules_version
                    ? "Frame '{$avatarFrame->name}' updated on rules version {$avatarFrame->rules_version}."
                    : "Frame '{$avatarFrame->name}' updated.",
                'frame' => $this->frameJson($avatarFrame),
            ]);
        }

        return redirect()->route('admin.gamification.frames.show', $avatarFrame)
            ->with('success', $previousRules !== (int) $avatarFrame->rules_version
                ? "Frame '{$avatarFrame->name}' updated on rules version {$avatarFrame->rules_version}."
                : "Frame '{$avatarFrame->name}' updated.");
    }

    public function toggle(Request $request, AvatarFrame $avatarFrame)
    {
        $this->authorizePermission('avatar_frames.edit');

        $avatarFrame->update(['is_active' => ! $avatarFrame->is_active]);
        $this->audit('frame.toggled', $avatarFrame, ['is_active' => ! $avatarFrame->is_active]);
        $this->invalidateOwners($avatarFrame);

        $message = $avatarFrame->is_active
            ? "Frame '{$avatarFrame->name}' is now available."
            : "Frame '{$avatarFrame->name}' is disabled. Existing owners keep their history, but nobody can equip it.";

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'frame' => $this->frameJson($avatarFrame)]);
        }

        return back()->with('success', $message);
    }

    /**
     * Delete a frame that has never been issued; disable anything somebody owns.
     */
    public function destroy(Request $request, AvatarFrame $avatarFrame)
    {
        $this->authorizePermission('avatar_frames.delete');

        if ($avatarFrame->is_default) {
            throw ValidationException::withMessages(['frame' => 'The default frame cannot be deleted — disable it instead once a replacement is in place.']);
        }

        if ($avatarFrame->unlocks()->exists()) {
            throw ValidationException::withMessages([
                'frame' => "Frame '{$avatarFrame->name}' has been issued to at least one employee. Disable it instead of deleting.",
            ]);
        }

        if ($avatarFrame->asset_path) {
            Storage::disk('public')->delete($avatarFrame->asset_path);
        }

        $name = $avatarFrame->name;
        $avatarFrame->delete();
        AuditLogger::record('frame.deleted', 'gamification.frames', null, ['name' => $name], null, $request->user()->id);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => "Unused frame '{$name}' deleted."]);
        }

        return redirect()->route('admin.gamification.frames.index')
            ->with('success', "Unused frame '{$name}' deleted.");
    }

    public function award(Request $request, AvatarFrame $avatarFrame)
    {
        $this->authorizePermission('avatar_frames.award');

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $subject = User::query()->findOrFail($data['user_id']);

        $unlock = $this->unlocks->grant($subject, $avatarFrame, [
            'source_type' => 'manual_admin',
            'source_id' => (string) $request->user()->id,
            'trigger_type' => 'manual_admin',
            'trigger_reference' => (string) $request->user()->id,
            'reason' => $data['reason'],
            'actor' => $request->user(),
            'metadata' => ['awarded_by' => $request->user()->name, 'subject' => $subject->name],
            'allow_restore' => true,
        ]);

        $message = $unlock
            ? "{$avatarFrame->name} frame awarded to {$subject->name}."
            : "{$subject->name} already owns this frame.";

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'unlock_id' => $unlock?->id]);
        }

        return back()->with('success', $message)->with('frame_unlock_id', $unlock?->id);
    }

    public function revoke(Request $request, EmployeeUnlockedFrame $unlock)
    {
        $this->authorizePermission('avatar_frames.revoke');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->unlocks->revoke($unlock, $request->user(), $data['reason']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Frame ownership revoked and the audit trail updated.']);
        }

        return back()->with('success', 'Frame ownership revoked and the audit trail updated.');
    }

    private function audit(string $action, AvatarFrame $frame, ?array $before = null): void
    {
        AuditLogger::record($action, 'gamification.frames', $frame->id, $before, [
            'name' => $frame->name,
            'rarity' => $frame->rarity,
            'category' => $frame->category,
            'visual_preset' => $frame->visual_preset,
            'unlock_type' => $frame->unlock_type,
            'rules_version' => $frame->rules_version,
            'is_active' => (bool) $frame->is_active,
        ], auth()->id());
    }

    private function storeArtwork(AvatarFrameRequest $request, string $slug): ?string
    {
        if (! $request->hasFile('artwork')) {
            return null;
        }

        $extension = strtolower((string) $request->file('artwork')->getClientOriginalExtension());

        return $request->file('artwork')->storeAs(
            'frames',
            preg_replace('/[^a-z0-9_-]/', '', $slug).'.'.$extension,
            'public'
        );
    }

    private function invalidateOwners(AvatarFrame $frame): void
    {
        User::query()
            ->whereIn('id', EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->distinct()->pluck('user_id'))
            ->each(fn (User $user) => app(\App\Gamification\Frames\Services\FrameDisplayResolver::class)->forget($user));
    }
}
