<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request)
    {
        $query = Customer::with(['creator', 'assignedPerson'])
            ->withCount(['projects', 'invoices'])
            ->applyDataScope($request->user(), 'customers');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $customers = $query->latest()->paginate($this->perPage($request));

        return $this->paginated(
            $customers,
            $customers->getCollection()->map(function (Customer $customer) {
                return $this->customerPayload($customer) + [
                    'projects_count' => (int) $customer->projects_count,
                    'invoices_count' => (int) $customer->invoices_count,
                ];
            })->values()->all(),
            'Customers loaded.'
        );
    }

    public function show(Request $request, Customer $customer)
    {
        $this->ensureVisible($request, $customer);

        $customer->load(['creator', 'assignedPerson'])->loadCount(['projects', 'invoices']);

        return $this->sendResponse(
            $this->customerPayload($customer) + [
                'projects_count' => (int) $customer->projects_count,
                'invoices_count' => (int) $customer->invoices_count,
            ],
            'Customer loaded.'
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:customers,email',
            'phone' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'brands' => 'nullable|string|max:1000',
            'address' => 'nullable|string',
            'status' => 'nullable|in:active,inactive',
            'designated_person' => 'nullable|string|max:255',
            'assigned_to' => 'nullable|exists:users,id',
            'portal_enabled' => 'nullable|boolean',
        ]);

        $customer = Customer::create([
            ...$validated,
            'status' => $validated['status'] ?? 'active',
            'created_by' => $request->user()->id,
        ]);
        app(\App\Services\ClientPortalProvisioningService::class)->ensureUser($customer);

        return $this->sendResponse($this->customerPayload($customer), 'Customer created.', 201);
    }

    public function update(Request $request, Customer $customer)
    {
        $this->ensureVisible($request, $customer);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('customers', 'email')->ignore($customer->id)],
            'phone' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'brands' => 'nullable|string|max:1000',
            'address' => 'nullable|string',
            'status' => 'nullable|in:active,inactive',
            'designated_person' => 'nullable|string|max:255',
            'assigned_to' => 'nullable|exists:users,id',
            'portal_enabled' => 'nullable|boolean',
        ]);

        $customer->update($validated);

        return $this->sendResponse($this->customerPayload($customer->fresh()->load(['creator', 'assignedPerson'])), 'Customer updated.');
    }

    public function destroy(Request $request, Customer $customer)
    {
        $this->ensureVisible($request, $customer);

        if ($customer->invoices()->exists()) {
            return $this->sendError('This customer has invoices and cannot be deleted.', [], 409);
        }

        $customer->delete();

        return $this->sendResponse([], 'Customer deleted.');
    }

    private function ensureVisible(Request $request, Customer $customer): void
    {
        $visible = Customer::query()
            ->applyDataScope($request->user(), 'customers')
            ->whereKey($customer->getKey())
            ->exists();

        abort_unless($visible, 404);
    }
}