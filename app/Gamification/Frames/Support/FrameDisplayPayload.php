<?php

namespace App\Gamification\Frames\Support;

use App\Gamification\Frames\Models\AvatarFrame;

/**
 * The framed-avatar contract the React client draws from.
 *
 * The client owns no styling rules of its own: it receives colours, geometry and
 * effects already checked against config/gamification.php, so a frame re-tuned by an
 * admin changes everywhere at once and a bad value can never reach a style attribute.
 */
class FrameDisplayPayload
{
    /**
     * @param  array<string, mixed>  $display  output of FrameDisplayResolver::resolve()
     * @return array<string, mixed>
     */
    public static function fromDisplay(array $display): array
    {
        $overlay = $display['primary_overlay'] ?? null;
        $overlayFrame = $overlay?->frame;

        return array_merge(self::visual(
            $display['display_frame'] ?? $display['frame'] ?? null,
            (array) ($display['colors'] ?? []),
            (array) ($display['effects'] ?? []),
            (string) ($display['visual_preset'] ?? 'iron'),
            (string) ($display['rarity'] ?? 'iron'),
            (string) ($display['rarity_label'] ?? 'Iron'),
            $display['asset_path'] ?? null,
        ), [
            'name' => (string) ($display['name'] ?? ''),
            'initials' => (string) ($display['initials'] ?? ''),
            'avatarUrl' => self::mediaUrl($display['avatar_url'] ?? null),
            'overlay' => $overlayFrame instanceof AvatarFrame ? self::frame($overlayFrame) : null,
            'label' => (string) ($display['accessibility_label'] ?? ''),
        ]);
    }

    /**
     * A definition shown before anyone owns it — the collection and admin previews.
     *
     * @return array<string, mixed>
     */
    public static function fromFrame(AvatarFrame $frame): array
    {
        return array_merge(self::visual(
            $frame,
            $frame->colors(),
            $frame->effects(),
            (string) $frame->visual_preset,
            (string) $frame->rarity,
            $frame->rarityLabel(),
            $frame->asset_path,
        ), [
            'name' => $frame->name,
            'initials' => '',
            'avatarUrl' => null,
            'overlay' => null,
            'label' => $frame->rarityLabel().' frame',
        ]);
    }

    /**
     * The frame row on its own, for tags and legends that name a recognition.
     *
     * @return array<string, mixed>
     */
    public static function frame(AvatarFrame $frame): array
    {
        return [
            'id' => (int) $frame->id,
            'slug' => $frame->slug,
            'name' => $frame->name,
            'rarity' => (string) $frame->rarity,
            'rarityLabel' => $frame->rarityLabel(),
            'color' => $frame->colors()['primary'],
        ];
    }

    /**
     * @param  array<string, mixed>  $colors
     * @param  array<int, mixed>  $effects
     * @return array<string, mixed>
     */
    private static function visual(
        ?AvatarFrame $frame,
        array $colors,
        array $effects,
        string $preset,
        string $rarity,
        string $rarityLabel,
        ?string $assetPath,
    ): array {
        $presets = (array) config('gamification.visual_presets', []);
        $allowed = (array) config('gamification.effects', ['static']);
        $iron = (string) config('gamification.rarity_colors.iron', '#8B95A5');
        $hex = fn (?string $value): ?string => AvatarFrame::isHexColor($value) ? trim((string) $value) : null;
        $primary = $hex(self::color($colors, 'primary')) ?? $iron;
        $secondary = $hex(self::color($colors, 'secondary')) ?? $primary;
        $glow = $hex(self::color($colors, 'glow')) ?? $primary;

        return [
            'frameId' => $frame?->id ? (int) $frame->id : null,
            'slug' => $frame?->slug ?? null,
            'preset' => array_key_exists($preset, $presets) ? $preset : 'iron',
            'rarity' => preg_replace('/[^a-z0-9_-]/', '', strtolower($rarity)) ?: 'iron',
            'rarityLabel' => $rarityLabel,
            'colors' => ['primary' => $primary, 'secondary' => $secondary, 'glow' => $glow],
            'effects' => array_values(array_intersect(array_map('strval', $effects), $allowed)),
            'assetUrl' => self::artworkUrl($assetPath),
        ];
    }

    private static function color(array $colors, string $key): ?string
    {
        $value = $colors[$key] ?? null;

        return is_string($value) ? trim($value) : null;
    }

    /**
     * Artwork is admin-entered, so only a plain path or absolute URL is passed on.
     *
     * Storage::disk('public')->storeAs() returns a bare path such as `frames/gold.png`,
     * which no browser can load; it becomes the /storage/ URL here so the client's own
     * URL allowlist — which only trusts absolute URLs and root paths — keeps the artwork.
     */
    private static function artworkUrl(?string $asset): ?string
    {
        if (! is_string($asset) || $asset === '' || str_contains($asset, '..')) {
            return null;
        }

        if (preg_match('#^(?:https?://|/)[^"\'\\\\()]*$#', $asset)) {
            return $asset;
        }

        if (preg_match('#^storage/[a-z0-9._/-]+$#i', $asset)) {
            return asset($asset);
        }

        return preg_match('#^[a-z0-9._/-]+$#i', $asset) ? asset('storage/'.$asset) : null;
    }

    private static function mediaUrl(?string $url): ?string
    {
        return is_string($url) && $url !== '' && preg_match('#^(?:https?://|/|data:image/)#', $url) ? $url : null;
    }
}
