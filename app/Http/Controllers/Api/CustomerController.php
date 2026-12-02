<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CustomerController extends BaseApiController
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Customer::class);
        $query = Customer::with(['creator', 'assignedPerson']);

        // Data scope. No-op for the admin.
        $query->applyDataScope($request->user(), 'customers');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->assigned_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('brands', 'like', "%{$search}%");
            });
        }

        $customers = $query->latest()->paginate(15)->withQueryString();

        return $this->sendResponse(
            CustomerResource::collection($customers)->response()->getData(true),
            'Customers retrieved successfully.'
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreCustomerRequest $request)
    {
        $this->authorize('create', Customer::class);
        $data = $request->validated();

        $customer = Customer::create([
            ...$data,
            'created_by' => Auth::id(),
        ]);

        return $this->sendResponse(new CustomerResource($customer), 'Customer created successfully.', 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Customer $customer)
    {
        $this->authorize('view', $customer);
        $customer->load(['creator', 'assignedPerson']);

        $invoices = $customer->invoices()->latest()->take(6)->get();

        return $this->sendResponse([
            'customer' => new CustomerResource($customer),
            'invoices' => $invoices,
            'metrics' => [
                'total_invoiced' => (float) $customer->invoices()->sum('total_amount'),
                'total_paid' => (float) $customer->invoices()->where('status', 'paid')->sum('total_amount'),
                'total_outstanding' => (float) $customer->invoices()->whereIn('status', ['sent', 'partially_paid', 'overdue'])->sum('total_amount'),
                'invoices_count' => $customer->invoices()->count(),
            ],
        ], 'Customer retrieved successfully.');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateCustomerRequest $request, Customer $customer)
    {
        $this->authorize('update', $customer);
        $data = $request->validated();

        $customer->update($data);

        return $this->sendResponse(new CustomerResource($customer), 'Customer updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Customer $customer)
    {
        $this->authorize('delete', $customer);
        try {
            $customer->delete();
        } catch (\Exception $e) {
            return $this->sendError('Failed to delete customer: ' . $e->getMessage());
        }

        return $this->sendResponse([], 'Customer deleted successfully.');
    }
}
