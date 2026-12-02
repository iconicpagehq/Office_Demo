<?php

namespace App\Http\Controllers;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Services\FrameCollectionService;
use App\Gamification\Frames\Services\FrameDisplayResolver;
use App\Gamification\Frames\Services\FrameEquipmentService;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Gamification\Frames\Support\FrameDisplayPayload;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * An employee's own frame collection.
 *
 * Self-service only: every action is applied to the authenticated user, so there
 * is no ownership check to get wrong and no permission to grant. Awarding a frame
 * to someone else lives in the admin surface.
 */
class FrameCollectionController extends Controller
{
    public function __construct(
        private readonly FrameCollectionService $collection,
        private readonly FrameEquipmentService $equipment,
        private readonly FrameUnlockEngine $unlocks,
        private readonly FrameDisplayResolver $displays,
    ) {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $this->unlocks->ensureDefaultFrame($user);

        $data = $this->collection->build($user);

        if ($request->wantsJson()) {
            $display = $this->displays->resolve($user, $user);

            return response()->json(['success' => true, 'data' => [
                'stats' => [
                    'owned' => $data['stats']['owned'],
                    'total' => $data['stats']['total'],
                    'completion' => $data['stats']['completion'],
                    'bestRarity' => $data['stats']['best_rarity'],
                    'equipped' => $data['stats']['equipped'],
                    'achievementCount' => $data['stats']['achievement_count'],
                ],
                'current' => FrameDisplayPayload::fromDisplay($display),
                'autoUpgrade' => (bool) $user->frame_auto_upgrade,
                'groups' => collect($data['rows'])->map(fn ($rows, $category) => [
                    'category' => $category,
                    'label' => AvatarFrame::CATEGORIES[$category] ?? ucfirst($category),
                    'frames' => collect($rows)->map(fn (array $row) => [
                        'id' => $row['frame']->id,
                        'slug' => $row['frame']->slug,
                        'name' => $row['frame']->name,
                        'description' => $row['frame']->description,
                        'rarity' => $row['frame']->rarityLabel(),
                        'status' => $row['status'],
                        'progress' => $row['progress'],
                        'isTemporary' => $row['is_temporary'],
                        'isDefault' => (bool) $row['frame']->is_default,
                        'unlockType' => $row['frame']->unlock_type,
                        'unlockedAt' => $row['unlocked_at']?->toIso8601String(),
                        'expiresAt' => $row['expires_at']?->toIso8601String(),
                        'grantReason' => $row['grant_reason'],
                        'preview' => FrameDisplayPayload::fromFrame($row['frame']),
                    ])->values(),
                ])->values(),
            ]]);
        }

        return view('profile.frames', [
            'user' => $user,
            'groups' => $data['rows'],
            'stats' => $data['stats'],
        ]);
    }

    /**
     * Equip a frame the employee already owns, or claim one they have just earned.
     */
    public function equip(Request $request, AvatarFrame $avatarFrame)
    {
        $user = $request->user();

        if (! $avatarFrame->is_active || ! $avatarFrame->isAvailable()) {
            throw ValidationException::withMessages(['frame' => 'This frame is not available right now.']);
        }

        if (! $this->owns($user, $avatarFrame)) {
            // Criteria are evaluated once, so a frame shown as "ready to unlock"
            // is granted here rather than waiting for the next verification event.
            $this->unlocks->evaluate($user, 'profile_claim', (string) $user->id);
        }

        if (! $this->owns($user, $avatarFrame)) {
            throw ValidationException::withMessages([
                'frame' => 'This frame is still locked. Keep completing verified work to earn it.',
            ]);
        }

        $this->equipment->equip($user, $avatarFrame);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $avatarFrame->name.' frame equipped.',
                'current' => FrameDisplayPayload::fromDisplay($this->displays->resolve($user, $user)),
            ]);
        }

        return back()->with('success', $avatarFrame->name.' frame equipped.');
    }

    /**
     * Drop back to the default frame every employee keeps.
     */
    public function revert(Request $request)
    {
        $user = $request->user();
        $this->unlocks->ensureDefaultFrame($user);
        $default = AvatarFrame::query()->where('is_default', true)->active()->first();

        if (! $default) {
            throw ValidationException::withMessages(['frame' => 'No default frame is configured.']);
        }

        $this->equipment->equip($user, $default);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $default->name.' frame equipped.',
                'current' => FrameDisplayPayload::fromDisplay($this->displays->resolve($user, $user)),
            ]);
        }

        return back()->with('success', $default->name.' frame equipped.');
    }

    public function autoUpgrade(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $user = $request->user();
        $previous = (bool) $user->frame_auto_upgrade;
        $this->equipment->setAutoUpgrade($user, (bool) $data['enabled']);

        AuditLogger::record('frame.auto_upgrade', 'gamification.frames', $user->id, [
            'frame_auto_upgrade' => $previous,
        ], [
            'frame_auto_upgrade' => (bool) $data['enabled'],
        ], $user->id);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $data['enabled']
                    ? 'Higher rarity frames will equip automatically.'
                    : 'Frames will stay as you set them.',
            ]);
        }

        return back()->with('success', $data['enabled']
            ? 'Higher rarity frames will equip automatically.'
            : 'Frames will stay as you set them.');
    }

    private function owns(User $user, AvatarFrame $frame): bool
    {
        return $user->frameUnlocks()
            ->where('avatar_frame_id', $frame->id)
            ->where('is_permanent', true)
            ->active()
            ->exists();
    }
}
