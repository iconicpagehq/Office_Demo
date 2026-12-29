<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Concerns\SerializesAdmin;
use App\Http\Controllers\Controller;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Rbac\Rbac;
use App\Services\ClientPortalProvisioningService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClientReportingController extends Controller
{
    use AuthorizesByPermission;
    use SerializesAdmin;

    /** No "@", so a username can never be mistaken for an email at sign-in. */
    private const USERNAME_RULES = ['string', 'min:3', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:users,username'];

    public function __construct(private readonly ClientPortalProvisioningService $provisioning)
    {
    }

    public function index(Request $request)
    {
        $this->authorizePermission('client_reporting.manage');

        $query = Customer::query()->withCount(['portalUsers', 'projects']);

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $customers = $query->orderBy('name')->paginate(15)->withQueryString();
        $unlinkedProjectsCount = Project::query()->whereNull('customer_id')->count();
        $leads = Lead::query()
            ->latest('id')
            ->limit(300)
            ->get(['id', 'name', 'company', 'email', 'phone']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'customers' => $customers->through(fn (Customer $customer) => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'company' => $customer->company,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                    'status' => $customer->status,
                    'portal_enabled' => (bool) $customer->portal_enabled,
                    'portal_users_count' => $customer->portal_users_count,
                    'projects_count' => $customer->projects_count,
                ]),
                'unlinked_projects_count' => $unlinkedProjectsCount,
                'leads' => $leads,
            ]]);
        }

        return view('admin.client_reporting.index', compact('customers', 'unlinkedProjectsCount'));
    }

    public function storeCustomer(Request $request)
    {
        $this->authorizePermission('client_reporting.manage');

        $validated = $request->validate([
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'name' => ['required', 'string', 'max:150'],
            'company' => ['nullable', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30'],
            'portal_enabled' => ['sometimes', 'boolean'],
            'create_portal_user' => ['sometimes', 'boolean'],
            'username' => [
                Rule::requiredIf(fn () => $request->boolean('create_portal_user', true)),
                'nullable', ...self::USERNAME_RULES,
            ],
        ]);

        $portalEnabled = $request->boolean('portal_enabled', true);

        $customer = Customer::create([
            'name' => $validated['name'],
            'company' => $validated['company'] ?? null,
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'status' => 'active',
            'portal_enabled' => $portalEnabled,
            'created_by' => $request->user()?->id,
        ]);

        if (! empty($validated['lead_id'])) {
            Lead::whereKey((int) $validated['lead_id'])
                ->whereNull('converted_to_customer_id')
                ->update(['converted_to_customer_id' => $customer->id]);
        }

        if ($request->boolean('create_portal_user', true)) {
            $this->provisioning->createUser($customer, [
                'name' => $validated['name'],
                'username' => $validated['username'],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => "Client panel for {$customer->name} created.",
            'data' => [
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                ],
            ],
        ], 201);
    }

    public function show(Request $request, Customer $customer)
    {
        $this->authorizePermission('client_reporting.manage');

        $portalUsers = $customer->portalUsers()
            ->with(['roles', 'clientProfile'])
            ->orderBy('users.name')
            ->get();

        $attachableUsers = User::role(Rbac::CLIENT_REPORTING_ROLE)
            ->active()
            ->whereDoesntHave('portalCustomers', fn ($q) => $q->where('customers.id', $customer->id))
            ->orderBy('name')
            ->get(['id', 'name', 'username', 'email']);

        $unlinkedProjects = Project::query()
            ->whereNull('customer_id')
            ->latest('id')
            ->limit(8)
            ->get(['id', 'title', 'client_name', 'created_at']);

        $visibleProjectsCount = $customer->projects()
            ->where('client_visible', true)
            ->where('status', '!=', 'archived')
            ->count();

        $visiblePostsCount = $customer->contentPosts()
            ->where('client_visible', true)
            ->whereIn('status', ['scheduled', 'published'])
            ->count();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'company' => $customer->company,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                    'status' => $customer->status,
                    'portal_enabled' => (bool) $customer->portal_enabled,
                    'brands' => $customer->brands_list,
                    'designated_person' => $customer->designated_person,
                ],
                'portal_users' => $portalUsers->map(function (User $user) {
                    $summary = $this->adminUserSummary($user);
                    $profile = $user->clientProfile;
                    $summary['onboarding_complete'] = $profile?->isComplete() ?? false;
                    $summary['portal_cooldown'] = $profile?->isInCooldown() ?? false;
                    $summary['cooldown_until'] = $profile?->cooldownEndsAt()?->toIso8601String();
                    return $summary;
                })->values(),
                'attachable_users' => $attachableUsers,
                'unlinked_projects' => $unlinkedProjects->map(fn (Project $project) => [
                    'id' => $project->id,
                    'title' => $project->title,
                    'client_name' => $project->client_name,
                    'created_at' => $project->created_at?->toIso8601String(),
                ])->values(),
                'visible_projects_count' => $visibleProjectsCount,
                'visible_posts_count' => $visiblePostsCount,
            ]]);
        }

        return view('admin.client_reporting.manage', compact(
            'customer',
            'portalUsers',
            'attachableUsers',
            'unlinkedProjects',
            'visibleProjectsCount',
            'visiblePostsCount'
        ));
    }

    public function updatePortal(Request $request, Customer $customer)
    {
        $this->authorizePermission('client_reporting.manage');

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $this->provisioning->setPortalEnabled($customer, $request->boolean('enabled'));

        $message = $request->boolean('enabled')
            ? 'Customer portal access enabled.'
            : 'Customer portal access disabled.';

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function suggestUsername(Request $request)
    {
        $this->authorizePermission('client_reporting.manage');

        $validated = $request->validate(['name' => ['required', 'string', 'max:150']]);

        return response()->json(['success' => true, 'data' => [
            'username' => $this->provisioning->suggestUsername($validated['name']),
        ]]);
    }

    public function storeUser(Request $request, Customer $customer)
    {
        $this->authorizePermission('client_reporting.manage');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'username' => ['required', ...self::USERNAME_RULES],
        ]);

        $user = $this->provisioning->createUser($customer, $validated);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => "Portal user {$user->name} created and assigned."], 201);
        }

        return back()->with('success', "Portal user {$user->name} created and assigned.");
    }

    public function attachUser(Request $request, Customer $customer)
    {
        $this->authorizePermission('client_reporting.manage');

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $this->provisioning->attachExistingUser($customer, User::findOrFail($validated['user_id']));

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Existing portal user attached to this customer.']);
        }

        return back()->with('success', 'Existing portal user attached to this customer.');
    }

    public function detachUser(Request $request, Customer $customer, User $user)
    {
        $this->authorizePermission('client_reporting.manage');

        abort_unless($customer->portalUsers()->whereKey($user->getKey())->exists(), 404);

        $this->provisioning->detachUser($customer, $user);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => "{$user->name} no longer has access to this customer."]);
        }

        return back()->with('success', "{$user->name} no longer has access to this customer.");
    }

    public function toggleUser(Request $request, Customer $customer, User $user)
    {
        $this->authorizePermission('client_reporting.manage');

        $validated = $request->validate([
            'activate' => ['required', 'boolean'],
        ]);

        abort_unless($customer->portalUsers()->whereKey($user->getKey())->exists(), 404);

        $this->provisioning->setUserActive($customer, $user, $request->boolean('activate'));

        $message = $request->boolean('activate')
            ? "{$user->name} reactivated."
            : "{$user->name} deactivated and signed out.";

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function updateCooldown(Request $request, Customer $customer, User $user)
    {
        $this->authorizePermission('client_reporting.manage');

        if (! $customer->portalUsers()->whereKey($user->getKey())->exists()) {
            abort(404);
        }

        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:0', 'max:90'],
        ]);

        $days = (int) $validated['days'];
        $profile = $user->clientProfile;

        if (! $profile || ! $profile->isComplete()) {
            return response()->json([
                'success' => false,
                'message' => 'This user has not completed onboarding yet.',
            ], 422);
        }

        if ($days === 0) {
            $profile->forceFill([
                'portal_approved_at' => now(),
                'portal_approved_by' => $request->user()?->id,
                'cooldown_until' => null,
            ])->save();
            $message = "Portal unlocked for {$user->name}.";
        } else {
            $profile->forceFill([
                'portal_approved_at' => null,
                'portal_approved_by' => null,
                'cooldown_until' => now()->addDays($days),
            ])->save();
            $message = "Portal cooldown set to {$days} day(s) for {$user->name}.";
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'portal_cooldown' => $profile->isInCooldown(),
                'cooldown_until' => $profile->cooldownEndsAt()?->toIso8601String(),
            ],
        ]);
    }
}
