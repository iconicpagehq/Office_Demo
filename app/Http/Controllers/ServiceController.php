<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreServiceRequest;
use App\Http\Requests\UpdateServiceRequest;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ServiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {

        $this->authorize('viewAny', Service::class);

        $query = Service::with(['creator']);

        // Data scope. No-op for the admin.
        $query->applyDataScope($request->user(), 'services');

        // Apply filters
        if ($request->filled('frequency')) {
            $query->where('frequency', $request->frequency);
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $services = $query->latest()->paginate(15);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'services' => $services->through(fn (Service $service) => $this->serviceSummary($service)),
                'frequencies' => $this->frequencyOptions(),
                'abilities' => ['create' => $request->user()->can('create', Service::class)],
            ]]);
        }

        return view('services.index', compact('services'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {

        $this->authorize('create', Service::class);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'frequencies' => $this->frequencyOptions(),
                'defaults' => ['frequency' => 'monthly', 'is_active' => true],
                'abilities' => ['create' => true],
            ]]);
        }

        return view('services.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreServiceRequest $request)
    {

        $this->authorize('create', Service::class);

        $user = Auth::user();
        $data = $request->validated();
        $data['created_by'] = $user->id;
        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : true;

        // Clear custom_interval_days if frequency is not custom
        if ($data['frequency'] !== 'custom') {
            $data['custom_interval_days'] = null;
        }

        $service = Service::create($data);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Service created successfully.',
                'data' => ['id' => $service->id, 'redirect' => '/services/' . $service->id],
            ], 201);
        }

        return redirect()->route('services.index')
            ->with('success', 'Service created successfully.');
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Service $service)
    {

        $this->authorize('view', $service);

        $service->load(['creator', 'invoiceItems.invoice.customer']);

        if ($request->wantsJson()) {
            $details = $this->serviceSummary($service) + [
                'creator_name' => $service->creator?->name,
                'invoices_count' => $service->invoiceItems->count(),
                'usage' => $service->invoiceItems->take(20)->map(fn ($item) => [
                    'id' => $item->id,
                    'invoice_id' => $item->invoice_id,
                    'invoice_number' => $item->invoice?->invoice_number,
                    'customer_name' => $item->invoice?->customer?->name,
                    'invoice_date' => optional($item->invoice?->invoice_date)->toDateString(),
                    'quantity' => (float) $item->quantity,
                    'total' => (float) $item->total,
                    'status' => $item->invoice?->status,
                ])->values(),
                'abilities' => [
                    'update' => $request->user()->can('update', $service),
                    'delete' => $request->user()->can('delete', $service),
                ],
            ];

            return response()->json(['success' => true, 'data' => ['service' => $details]]);
        }

        return view('services.show', compact('service'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Service $service)
    {

        $this->authorize('update', $service);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'service' => $this->serviceFormData($service),
                'frequencies' => $this->frequencyOptions(),
            ]]);
        }

        return view('services.edit', compact('service'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateServiceRequest $request, Service $service)
    {

        $this->authorize('update', $service);

        $data = $request->validated();
        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : $service->is_active;

        // Clear custom_interval_days if frequency is not custom
        if ($data['frequency'] !== 'custom') {
            $data['custom_interval_days'] = null;
        }

        $service->update($data);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Service updated successfully.',
                'data' => ['id' => $service->id, 'redirect' => '/services/' . $service->id],
            ]);
        }

        return redirect()->route('services.show', $service)
            ->with('success', 'Service updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Service $service)
    {

        $this->authorize('delete', $service);

        // Check if service is used in any invoice items
        if ($service->invoiceItems()->count() > 0) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Cannot delete service that is used in invoices. Please deactivate it instead.'], 422);
            }

            return redirect()->route('services.index')
                ->with('error', 'Cannot delete service that is used in invoices. Please deactivate it instead.');
        }

        $service->delete();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Service deleted successfully.',
                'data' => ['redirect' => '/services'],
            ]);
        }

        return redirect()->route('services.index')
            ->with('success', 'Service deleted successfully.');
    }

    /** @return array<string, string> */
    private function frequencyOptions(): array
    {
        return [
            'one-time' => 'One Time',
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
            'quarterly' => 'Quarterly',
            'yearly' => 'Yearly',
            'custom' => 'Custom Interval',
        ];
    }

    private function serviceSummary(Service $service): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'description' => $service->description,
            'rate' => (float) $service->rate,
            'frequency' => $service->frequency,
            'frequency_label' => $service->frequency_label,
            'custom_interval_days' => $service->custom_interval_days,
            'is_active' => (bool) $service->is_active,
            'creator_name' => $service->relationLoaded('creator') ? $service->creator?->name : null,
            'created_at' => optional($service->created_at)?->toIso8601String(),
        ];
    }

    private function serviceFormData(Service $service): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'description' => $service->description,
            'rate' => (float) $service->rate,
            'frequency' => $service->frequency,
            'custom_interval_days' => $service->custom_interval_days,
            'is_active' => (bool) $service->is_active,
        ];
    }
}
