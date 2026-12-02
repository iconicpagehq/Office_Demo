<?php

namespace App\Http\Controllers\AppApi;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Models\User;
use App\Services\NotificationFeed;
use Illuminate\Http\Request;

class NotificationController extends BaseApiController
{
    use ApiHelpers;

    public function index(Request $request)
    {
        $user = $request->user();
        $filter = (string) $request->query('filter', 'all');

        $query = $this->queryFor($user);

        if ($filter === 'unread') {
            $query->whereNull('read_at');
        } elseif ($filter === 'read') {
            $query->whereNotNull('read_at');
        }

        $notifications = $query->paginate($this->perPage($request, 20));

        return $this->paginated(
            $notifications,
            $notifications->getCollection()->map(fn ($notification) => $this->notificationPayload($notification))->values()->all(),
            'Notifications loaded.'
        );
    }

    public function unreadCount(Request $request)
    {
        $user = $request->user();

        $count = $user->isAdmin()
            ? app(NotificationFeed::class)->unreadCount($user)
            : $user->unreadNotifications()->count();

        return $this->sendResponse(['unread_count' => $count], 'Unread count loaded.');
    }

    public function markAllAsRead(Request $request)
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            $marked = app(NotificationFeed::class)->markAllAsRead($user);
        } else {
            $unread = $user->unreadNotifications()->get();
            $marked = $unread->count();
            $unread->markAsRead();
        }

        return $this->sendResponse(['marked' => $marked], 'Notifications marked as read.');
    }

    public function markAsRead(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        return $this->sendResponse($this->notificationPayload($notification), 'Notification marked as read.');
    }

    public function markAsUnread(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->update(['read_at' => null]);

        return $this->sendResponse($this->notificationPayload($notification->fresh()), 'Notification marked as unread.');
    }

    public function destroy(Request $request, string $id)
    {
        $request->user()->notifications()->findOrFail($id)->delete();

        return $this->sendResponse([], 'Notification deleted.');
    }

    private function queryFor(User $user)
    {
        return $user->isAdmin()
            ? app(NotificationFeed::class)->allQuery($user)
            : $user->notifications()->latest();
    }
}