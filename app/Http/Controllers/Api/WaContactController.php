<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Models\User;
use App\Rbac\DataScope;
use App\Services\WaConversationService;
use App\Support\WaPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who the office has spoken to on WhatsApp.
 *
 * A contact exists because a number appeared in a thread, not because somebody
 * imported it. That is also why the CRM links are kept beside the record rather
 * than replacing it: a person can be a lead, a customer, both, or neither, and
 * inventing a lead from a phone number is how a pipeline fills with duplicates.
 */
class WaContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaContact::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'linked' => ['nullable', 'in:any,none,lead,customer'],
            'opted_out' => ['nullable', 'in:1,true'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $query = WaContact::query()
            ->with(['lead:id,name,status', 'conversations:id,contact_id,unread_count,last_message_at,status'])
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id');

        $this->restrictTo($query, $request->user());

        if (! empty($filters['opted_out'])) {
            $query->whereNotNull('opted_out_at');
        }

        match ($filters['linked'] ?? 'any') {
            'none' => $query->whereNull('lead_id')->whereNull('customer_id'),
            'lead' => $query->whereNotNull('lead_id'),
            'customer' => $query->whereNotNull('customer_id'),
            'any' => $query,
            default => $query,
        };

        $term = trim((string) ($filters['q'] ?? ''));

        if ($term !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
            $digits = WaPhone::normalize($term);

            $query->where(function ($w) use ($like, $digits): void {
                $w->where('saved_name', 'like', $like)
                    ->orWhere('push_name', 'like', $like)
                    ->orWhere('company', 'like', $like)
                    ->orWhere('phone', 'like', '%'.($digits ?? $term).'%');
            });
        }

        $page = $query->paginate((int) ($filters['per_page'] ?? 30))->withQueryString();

        return response()->json([
            'success' => true,
            'data' => [
                'contacts' => $page->getCollection()->map(fn (WaContact $c) => $this->present($c)),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ],
            ],
        ]);
    }

    public function show(Request $request, WaContact $contact): JsonResponse
    {
        $this->authorize('view', $contact);

        $threads = $contact->conversations()->visibleTo($request->user())->orderByDesc('id')->limit(20)->get();

        return response()->json([
            'success' => true,
            'data' => array_merge($this->present($contact->load(['lead', 'customer', 'conversations'])), [
                'threads' => $threads->map(fn (WaConversation $c) => [
                    'id' => $c->id,
                    'status' => $c->status,
                    'unread_count' => (int) $c->unread_count,
                    'last_message_at' => optional($c->last_message_at)->toIso8601String(),
                ]),
            ]),
        ]);
    }

    /**
     * What the office knows about this number.
     *
     * `opted_out` is a real flag with a real consequence: campaigns refuse the
     * number while it is set. Clearing it is allowed — a customer who asks to be
     * contacted again has withdrawn their own STOP — but it is written as an
     * explicit change, not as a side effect of editing a name.
     */
    public function update(Request $request, WaContact $contact): JsonResponse
    {
        $this->authorize('update', $contact);

        $validated = $request->validate([
            'saved_name' => ['nullable', 'string', 'max:120'],
            'company' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:190'],
            'opted_out' => ['nullable', 'boolean'],
        ]);

        // A name is labelling; the opt-out flag is the thing that keeps a campaign
        // away from a number, so switching it either way is a manager decision.
        if (array_key_exists('opted_out', $validated) && (bool) $validated['opted_out'] !== $contact->isOptedOut()) {
            $this->authorize('manageOptOut', $contact);
        }

        $changes = [];

        foreach (['saved_name', 'company'] as $field) {
            if (array_key_exists($field, $validated)) {
                $value = trim((string) $validated[$field]);
                $changes[$field] = $value === '' ? null : Str::limit($value, 160);
            }
        }

        if (array_key_exists('email', $validated)) {
            $changes['email'] = filter_var($validated['email'], FILTER_VALIDATE_EMAIL) ?: null;
        }

        if (array_key_exists('opted_out', $validated)) {
            $changes['opted_out_at'] = $validated['opted_out'] ? now() : null;
            $changes['opt_out_reason'] = $validated['opted_out'] ? 'Marked opted out in the CRM.' : null;
        }

        if ($changes !== []) {
            $contact->forceFill($changes)->save();
        }

        return response()->json(['success' => true, 'data' => $this->present($contact->fresh())]);
    }

    /**
     * Attach a lead, or make one from this contact and attach that.
     *
     * Matching runs first: if the number already has a lead the contact is simply
     * linked, because a second row for the same person is the failure this whole
     * screen exists to avoid.
     */
    public function linkLead(Request $request, WaContact $contact): JsonResponse
    {
        $this->authorize('link', $contact);

        $validated = $request->validate([
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'create' => ['nullable', 'boolean'],
            'name' => ['nullable', 'string', 'max:120'],
            'company' => ['nullable', 'string', 'max:160'],
            'source' => ['nullable', 'string', 'max:60'],
        ]);

        if (! empty($validated['lead_id'])) {
            $lead = Lead::query()->applyDataScope($request->user(), 'leads')->find($validated['lead_id']);

            if ($lead === null) {
                return response()->json(['success' => false, 'message' => 'That lead does not exist or is outside your access.'], 422);
            }

            $this->apply($contact, $lead);

            return response()->json(['success' => true, 'data' => ['lead_id' => $lead->id, 'name' => $lead->name]]);
        }

        if (empty($validated['create'])) {
            return response()->json(['success' => false, 'message' => 'Pick a lead or ask to create one.'], 422);
        }

        $existing = app(WaConversationService::class)->matchLead($contact->phone);

        if ($existing !== null) {
            $this->apply($contact, $existing);

            return response()->json([
                'success' => true,
                'message' => 'That number was already in the pipeline — linked instead of duplicated.',
                'data' => ['lead_id' => $existing->id, 'name' => $existing->name, 'reused' => true],
            ]);
        }

        $lead = Lead::query()->create([
            'name' => Str::limit(trim((string) ($validated['name'] ?? '')) ?: $contact->displayName(), 120),
            'phone' => $contact->phone,
            'company' => Str::limit(trim((string) ($validated['company'] ?? $contact->company ?? '')), 120) ?: null,
            'source' => Str::limit(trim((string) ($validated['source'] ?? '')) ?: 'WhatsApp', 60),
            'status' => 'new',
            'created_by' => $request->user()->id,
            // A rep who can only see their own pipeline gets their own name on it;
            // a manager leaves it in the unassigned pool so it can be routed.
            'assigned_to' => DataScope::scopeFor($request->user(), 'leads') === DataScope::ALL ? null : $request->user()->id,
        ]);

        $this->apply($contact, $lead);

        return response()->json([
            'success' => true,
            'message' => 'Lead created and the chat linked.',
            'data' => ['lead_id' => $lead->id, 'name' => $lead->name],
        ], 201);
    }

    private function apply(WaContact $contact, Lead $lead): void
    {
        $contact->forceFill(['lead_id' => $lead->id])->save();

        foreach ($contact->conversations()->get() as $conversation) {
            app(WaConversationService::class)->linkLead($conversation, $lead);
        }
    }

    /**
     * The inbox's reachability rule told from the contact's side.
     *
     * A number is yours when one of its threads is, or when it is linked to a lead
     * your scope covers. Without this the Contacts tab hands every number the office
     * has ever answered to anyone holding whatsapp.view — a directory nobody scoped.
     */
    private function restrictTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->can('whatsapp.manage')) {
            return;
        }

        $threadIds = WaConversation::query()->visibleTo($user)
            ->whereNotNull('contact_id')->select('contact_id');
        $leadIds = Lead::query()->applyDataScope($user, 'leads')->select('id');

        $query->where(function (Builder $w) use ($threadIds, $leadIds): void {
            $w->whereIn('id', $threadIds)->orWhereIn('lead_id', $leadIds);
        });
    }

    private function present(WaContact $contact): array    {
        return [
            'id' => $contact->id,
            'phone' => $contact->phone,
            'name' => $contact->displayName(),
            'saved_name' => $contact->saved_name,
            'push_name' => $contact->push_name,
            'company' => $contact->company,
            'email' => $contact->email,
            'opted_out' => $contact->opted_out_at !== null,
            'opt_out_reason' => $contact->opt_out_reason,
            'lead' => $contact->lead ? ['id' => $contact->lead->id, 'name' => $contact->lead->name, 'status' => $contact->lead->status] : null,
            'customer_id' => $contact->customer_id,
            'first_seen_at' => optional($contact->first_seen_at)->toIso8601String(),
            'last_seen_at' => optional($contact->last_seen_at)->toIso8601String(),
            'threads' => $contact->relationLoaded('conversations') ? $contact->conversations->count() : null,
        ];
    }
}
