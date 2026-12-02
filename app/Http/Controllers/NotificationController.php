<?php

namespace App\Http\Controllers;

use App\Services\NotificationFeed;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(private readonly NotificationFeed $feed)
    {
    }

    /**
     * Display the notifications page showing all, unread, or read notifications.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // 1. Filter (all, unread, read)
        $filter = $request->get('filter', 'all');

        $query = $this->feed->allQuery($user);

        if ($filter === 'unread') {
            $query->whereNull('read_at');
        } elseif ($filter === 'read') {
            $query->whereNotNull('read_at');
        }

        $notifications = $query->paginate(20)->withQueryString();

        $totalCount = $this->feed->allQuery($user)->count();
        $unreadCount = $this->feed->unreadCount($user);
        $readCount = max(0, $totalCount - $unreadCount);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'notifications' => $notifications->through(fn ($notification) => [
                        'id' => $notification->id,
                        'message' => $notification->data['message'] ?? 'Notification alert',
                        'url' => $notification->data['url'] ?? null,
                        'type' => $notification->data['type'] ?? null,
                        'read' => $notification->read_at !== null,
                        'read_at' => $notification->read_at?->toIso8601String(),
                        'created_at' => $notification->created_at?->toIso8601String(),
                        'created_at_human' => $notification->created_at?->diffForHumans(),
                        'created_at_label' => $notification->created_at?->format('M d, Y · h:i A'),
                    ]),
                    'filter' => $filter,
                    'counts' => [
                        'total' => $totalCount,
                        'unread' => $unreadCount,
                        'read' => $readCount,
                    ],
                ],
            ]);
        }

        return view('notifications.index', compact(
            'notifications',
            'filter',
            'totalCount',
            'unreadCount',
            'readCount'
        ));
    }

    /**
     * Manually mark all notifications as read.
     */
    public function markAllAsRead(Request $request)
    {
        $user = $request->user();
        $count = $this->feed->markAllAsRead($user);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'marked' => $count]);
        }

        return back()->with('success', 'All notifications marked as read.');
    }

    /**
     * Mark a single notification as read.
     */
    public function markAsRead(Request $request, string $id)
    {
        $user = $request->user();
        $notification = $user->notifications()->findOrFail($id);
        $notification->markAsRead();

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Notification marked as read.');
    }

    /**
     * Mark a single notification as unread.
     */
    public function markAsUnread(Request $request, string $id)
    {
        $user = $request->user();
        $notification = $user->notifications()->findOrFail($id);
        $notification->update(['read_at' => null]);

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Notification marked as unread.');
    }

    /**
     * Remove / dismiss a notification.
     */
    public function destroy(Request $request, string $id)
    {
        $user = $request->user();
        $notification = $user->notifications()->findOrFail($id);
        $notification->delete();

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Notification removed.');
    }
}
