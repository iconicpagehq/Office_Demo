<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Notifications\RecurringInvoiceGeneratedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function markAllAsRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()
            ->where('type', RecurringInvoiceGeneratedNotification::class)
            ->get()
            ->markAsRead();

        return back();
    }

    public function markAsRead(Request $request, string $id): RedirectResponse
    {
        $notification = $request->user()->notifications()
            ->where('type', RecurringInvoiceGeneratedNotification::class)
            ->findOrFail($id);

        $notification->markAsRead();

        return redirect()->to($this->safeRedirect($notification));
    }

    /**
     * The stored URL comes from our own notification payload; still, only
     * portal paths are followed so a bad row can never bounce a client off-site.
     */
    private function safeRedirect(object $notification): string
    {
        $url = (string) ($notification->data['url'] ?? '');
        $path = parse_url($url, PHP_URL_PATH);

        if (is_string($path) && str_starts_with($path, '/portal/')) {
            return $url;
        }

        $invoiceId = $notification->data['invoice_id'] ?? null;
        if ($invoiceId) {
            return route('portal.invoices.show', (int) $invoiceId);
        }

        return route('portal.dashboard');
    }
}
