<?php

namespace App\Support;

use App\Gamification\Frames\Services\FrameDisplayResolver;
use App\Gamification\Frames\Support\FrameDisplayPayload;
use App\Models\User;
use App\Rbac\Rbac;
use App\Services\NotificationFeed;

/**
 * Builds the payload the standalone React SPA needs on boot and after login.
 */
class SpaContext
{
    public static function for(User $user): array
    {
        $expenseLabel = Navigation::expenseScopeLabel($user);
        $teamChatUnread = \App\Models\TeamMessage::query()
            ->where('receiver_id', $user->id)
            ->whereNull('read_at')
            ->count();

        return [
            'user' => self::userPayload($user),
            'nav' => self::mapSections(Navigation::sections($user), $expenseLabel, $teamChatUnread),
            'urls' => [
                'dashboard' => route('dashboard'),
                'profile' => route('profile.show'),
                'logout' => route('logout'),
                'notifications' => route('notifications.index'),
                'forgot_password' => route('password.request'),
            ],
            'notificationCount' => app(NotificationFeed::class)->unreadCount($user),
        ];
    }

    public static function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar_url' => $user->avatar_url,
            'initials' => self::initials($user->name ?? ''),
            'designation' => $user->designation
                ? (\App\Rbac\Designation::forDepartment($user->department)[strtolower($user->designation)] ?? $user->designation)
                : ($user->getRoleNames()->first() ? ucwords(str_replace('_', ' ', $user->getRoleNames()->first())) : 'Member'),
            'role' => $user->getRoleNames()->first()
                ? ucwords(str_replace('_', ' ', $user->getRoleNames()->first()))
                : null,
            'department' => $user->department ?: null,
            'is_admin' => $user->isAdmin(),
            'permissions' => self::permissions($user),
            'frame' => FrameDisplayPayload::fromDisplay(
                app(FrameDisplayResolver::class)->resolve($user, $user)
            ),
        ];
    }

    /**
     * The SPA hides controls the user cannot use, mirroring Blade's @can gates.
     */
    private static function permissions(User $user): array
    {
        return array_values(array_filter(
            Rbac::permissions(),
            static fn (string $permission) => $user->can($permission)
        ));
    }

    private static function mapSections(array $sections, string $expenseLabel, int $teamChatUnread = 0): array
    {
        return array_map(function (array $section) use ($expenseLabel, $teamChatUnread) {
            return [
                'label' => $section['label'] ?? null,
                'items' => array_map(function (array $item) use ($expenseLabel, $teamChatUnread) {
                    $badge = $item['badge'] ?? false;
                    if (($item['_id'] ?? '') === 'team-chat') {
                        $badge = $teamChatUnread > 0 ? $teamChatUnread : false;
                    }

                    return [
                        'id' => $item['_id'],
                        'label' => $item['label'] === 'expenses.label' ? $expenseLabel : $item['label'],
                        'icon' => $item['icon'] ?? null,
                        'href' => $item['_href'],
                        'active' => (bool) ($item['_active'] ?? false),
                        'badge' => $badge,
                        'children' => array_map(fn (array $child) => [
                            'id' => $child['_id'],
                            'label' => $child['label'] === 'expenses.label' ? $expenseLabel : $child['label'],
                            'href' => $child['_href'],
                            'active' => (bool) ($child['_active'] ?? false),
                        ], $item['_children'] ?? []),
                    ];
                }, $section['items'] ?? []),
            ];
        }, $sections);
    }

    private static function initials(string $name): string
    {
        return collect(explode(' ', $name))
            ->filter()
            ->map(fn ($part) => strtoupper(substr($part, 0, 1)))
            ->take(2)
            ->implode('');
    }
}