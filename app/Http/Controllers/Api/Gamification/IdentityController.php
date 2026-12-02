<?php

namespace App\Http\Controllers\Api\Gamification;

use App\Gamification\Frames\Services\FrameDisplayResolver;
use App\Gamification\Frames\Support\FrameDisplayPayload;
use App\Http\Controllers\Api\BaseApiController;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Framed-avatar identity for a page of rows.
 *
 * A directory renders one avatar per row, and joining the frame tables into every
 * list endpoint would tie frame caching to forty different queries. Instead the
 * list stays as it was and the client asks for the identities once, which keeps the
 * resolver's three batched queries as the only frame cost on the screen.
 */
class IdentityController extends BaseApiController
{
    private const LIMIT = 300;

    public function __construct(private readonly FrameDisplayResolver $displays)
    {
    }

    public function batch(Request $request)
    {
        $raw = $request->query('ids', '');

        $ids = collect(is_array($raw) ? $raw : explode(',', (string) $raw))
            ->flatMap(fn ($value) => explode(',', (string) $value))
            ->map(fn ($id) => (int) trim($id))
            ->filter()
            ->unique()
            ->take(self::LIMIT);

        if ($ids->isEmpty()) {
            return $this->sendResponse(['identities' => (object) []], 'Nothing to load.');
        }

        $viewer = $request->user();
        $people = User::query()
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'avatar', 'equipped_avatar_frame_id', 'frame_auto_upgrade']);

        $displays = $this->displays->resolveMany($people, $viewer);

        return $this->sendResponse([
            'identities' => $people->mapWithKeys(
                fn (User $person) => [(string) $person->id => FrameDisplayPayload::fromDisplay($displays[(int) $person->id] ?? [])]
            )->all(),
        ], 'Identities loaded.');
    }
}
