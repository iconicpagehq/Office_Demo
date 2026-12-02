<?php

namespace App\Http\Controllers;

use App\Models\MarketingSuppression;
use App\Support\WaPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The do-not-contact list, visible to whoever holds
 * email_marketing.suppressions.manage (admin + sales manager).
 *
 * Two channels, one screen: a number that replied STOP and an address that
 * bounced are the same kind of fact about a person, and keeping them on separate
 * pages is how an opt-out gets lost. Releasing a row is a deliberate two-click
 * act, and the row keeps its reason, so a bounced address cannot be quietly
 * re-labelled as an unsubscribe.
 */
class MarketingSuppressionController extends Controller
{
    public function index(Request $request): View|JsonResponse
    {
        $suppressions = MarketingSuppression::query()
            ->search($request->query('q'))
            ->when($request->filled('channel'), fn ($q) => $q->where('channel', $this->channel($request->query('channel'))))
            ->when($request->filled('reason'), fn ($q) => $q->where('reason', $request->query('reason')))
            ->with(['lead:id,name', 'user:id,name'])
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        if ($this->wantsJson($request)) {
            $suppressions->through(fn (MarketingSuppression $row) => [
                'id' => $row->id,
                'channel' => $row->channel,
                'contact' => $row->contact,
                'email' => $row->email,
                'phone' => $row->phone,
                'reason' => $row->reason,
                'notes' => $row->notes,
                'created_at' => $row->created_at?->toIso8601String(),
                'created_human' => $row->created_at?->format('d M Y'),
                'lead' => $row->lead ? ['id' => $row->lead->id, 'name' => $row->lead->name] : null,
                'added_by' => $row->user?->name,
            ]);

            return response()->json([
                'success' => true,
                'data' => $suppressions,
                'reasons' => MarketingSuppression::REASONS,
                'channels' => [MarketingSuppression::CHANNEL_EMAIL, MarketingSuppression::CHANNEL_WHATSAPP],
            ]);
        }

        return view('marketing.suppressions.index', compact('suppressions'));
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $channel = $this->channel($request->input('channel', MarketingSuppression::CHANNEL_EMAIL));

        if ($channel === MarketingSuppression::CHANNEL_WHATSAPP) {
            $data = $request->validate([
                'phone' => 'required|string|max:20',
                'notes' => 'nullable|string|max:500',
            ]);

            $digits = WaPhone::normalize($data['phone']);

            if ($digits === null) {
                return $this->refuse($request, 'Enter a reachable number with its country code.');
            }

            MarketingSuppression::suppressPhone(
                $digits,
                MarketingSuppression::REASON_MANUAL,
                null,
                $request->user()->id,
                $data['notes'] ?? null,
            );

            return $this->confirmed($request, 'That number will not receive automated messages.');
        }

        $data = $request->validate([
            'email' => 'required|email:rfc|max:255',
            'notes' => 'nullable|string|max:500',
        ]);

        MarketingSuppression::suppress(
            $data['email'],
            MarketingSuppression::REASON_MANUAL,
            null,
            $request->user()->id,
            $data['notes'] ?? null,
        );

        return $this->confirmed($request, 'That address will not receive campaign mail.');
    }

    public function destroy(Request $request, MarketingSuppression $suppression): RedirectResponse|JsonResponse
    {
        $contact = (string) $suppression->contact;
        $mail = $suppression->channel !== MarketingSuppression::CHANNEL_WHATSAPP;
        $suppression->delete();

        $message = $mail
            ? $contact.' was released from the suppression list.'
            : $contact.' may receive automated messages again.';

        if ($this->wantsJson($request)) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    private function channel(mixed $value): string
    {
        return in_array((string) $value, [MarketingSuppression::CHANNEL_EMAIL, MarketingSuppression::CHANNEL_WHATSAPP], true)
            ? (string) $value
            : MarketingSuppression::CHANNEL_EMAIL;
    }

    private function confirmed(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($this->wantsJson($request)) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    private function refuse(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($this->wantsJson($request)) {
            return response()->json(['success' => false, 'message' => $message], 422);
        }

        return back()->with('error', $message)->withInput();
    }

    private function wantsJson(Request $request): bool
    {
        return $request->wantsJson() || $request->ajax();
    }
}
