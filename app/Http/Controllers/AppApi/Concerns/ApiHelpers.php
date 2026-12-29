<?php

namespace App\Http\Controllers\AppApi\Concerns;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * Shared serialisation and pagination helpers for the Android app API.
 *
 * All AppApi controllers return the `success/data/message` envelope inherited
 * from BaseApiController; this trait keeps list shapes and user payloads
 * identical across every module.
 */
trait ApiHelpers
{
    protected function perPage(Request $request, int $default = 15): int
    {
        return max(1, min(100, (int) $request->integer('per_page', $default)));
    }

    /**
     * @param  array<int, mixed>  $items
     */
    protected function paginated(LengthAwarePaginator $paginator, array $items, string $message): \Illuminate\Http\JsonResponse
    {
        return $this->sendResponse([
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ], $message);
    }

    protected function userPayload(User $user, bool $withPortal = false): array
    {
        $isAdmin = $user->isAdmin();
        $isClient = $user->isClientReportingUser() && ! $isAdmin;
        $isStaff = ! $isAdmin && ! $isClient;
        $role = $isAdmin ? 'admin' : ($isClient ? 'client' : 'staff');
        $profile = $isClient
            ? ($user->relationLoaded('clientProfile') ? $user->clientProfile : $user->clientProfile)
            : null;

        $payload = [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            // The apps expect a string here; username-only clients have no email.
            'email' => $user->email ?? '',
            'avatar_url' => $user->avatar_url,
            'designation' => $user->designation,
            'department' => $user->department,
            'role' => $role,
            'staff_role' => $isClient ? null : ($user->getRoleNames()->first() ?? $role),
            'is_admin' => $isAdmin,
            'is_staff' => $isStaff,
            'is_manager' => $user->isManager(),
            'is_sales' => $user->isSales(),
            'is_hr' => $user->isHr(),
            'is_client' => $isClient,
            'onboarding_complete' => $isClient ? ($profile?->completed_at !== null) : true,
            'portal_cooldown' => $isClient ? ($profile?->isInCooldown() ?? false) : false,
            'cooldown_until' => $isClient ? $this->iso($profile?->cooldownEndsAt()) : null,
            'created_at' => $this->iso($user->created_at),
        ];

        if (! $isClient) {
            $payload['permissions'] = $user->getAllPermissions()->pluck('name')->values()->all();
        }

        if ($withPortal && $isClient) {
            $payload['portal_customers'] = $user->portalCustomers()
                ->where('customers.status', 'active')
                ->where('customers.portal_enabled', true)
                ->orderBy('customers.name')
                ->get(['customers.id', 'customers.name'])
                ->map(fn ($customer) => ['id' => $customer->id, 'name' => $customer->name])
                ->values();
            $payload['client_profile'] = $profile ? $this->clientProfilePayload($profile) : null;
        }

        return $payload;
    }

    protected function userBrief(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'department' => $user->department,
            'designation' => $user->designation,
            'avatar_url' => $user->avatar_url,
        ];
    }

    protected function clientProfilePayload($profile): array
    {
        return [
            'phone' => $profile->phone,
            'designation' => $profile->designation,
            'business_type' => $profile->business_type,
            'company_name' => $profile->company_name,
            'website' => $profile->website,
            'gst_number' => $profile->gst_number,
            'address' => $profile->address,
            'city' => $profile->city,
            'state' => $profile->state,
            'postal_code' => $profile->postal_code,
            'country' => $profile->country,
            'billing_name' => $profile->billing_name,
            'billing_email' => $profile->billing_email,
            'billing_phone' => $profile->billing_phone,
            'preferred_contact' => $profile->preferred_contact,
            'notes' => $profile->notes,
            'questionnaire' => $profile->questionnaire ?? [],
            'completed_at' => $this->iso($profile->completed_at),
        ];
    }

    protected function notificationPayload(DatabaseNotification $notification): array
    {
        return [
            'id' => $notification->id,
            'type' => class_basename((string) $notification->type),
            'message' => $notification->data['message'] ?? 'New notification',
            'url' => $notification->data['url'] ?? null,
            'data' => $notification->data,
            'read' => $notification->read_at !== null,
            'read_at' => $this->iso($notification->read_at),
            'created_at' => $this->iso($notification->created_at),
            'created_at_human' => $notification->created_at?->diffForHumans(),
        ];
    }

    protected function iso(CarbonInterface|\DateTimeInterface|null $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return Carbon::instance($date)->toIso8601String();
    }

    protected function dateOnly(CarbonInterface|\DateTimeInterface|null $date): ?string
    {
        return $date === null ? null : Carbon::instance($date)->format('Y-m-d');
    }

    protected function fileUrl(?string $path): ?string
    {
        return $path ? asset('storage/' . ltrim($path, '/')) : null;
    }
}