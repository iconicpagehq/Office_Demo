<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SerializesContent;
use App\Http\Requests\StoreBrandRequest;
use App\Http\Requests\UpdateBrandRequest;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\SocialAccount;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    use SerializesContent;

    /**
     * Display a listing of the brands.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Brand::class);

        $query = Brand::query()
            ->with(['client', 'socialAccounts'])
            ->withCount(['contentPosts', 'socialAccounts']);

        if ($request->filled('client_id')) {
            $query->where('customer_id', $request->input('client_id'));
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('search')) {
            $search = '%' . trim($request->input('search')) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', $search)
                  ->orWhere('industry', 'like', $search)
                  ->orWhere('description', 'like', $search)
                  ->orWhereHas('client', function ($cq) use ($search) {
                      $cq->where('name', 'like', $search)
                         ->orWhere('company', 'like', $search);
                  });
            });
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $brands = $query->latest('id')->paginate($perPage)->withQueryString();
        $clients = Customer::orderBy('name')->get(['id', 'name', 'company']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'brands' => $brands->through(fn (Brand $brand) => $this->contentBrandPayload($brand)),
                'clients' => $clients,
                'abilities' => [
                    'create' => $request->user()->can('create', Brand::class),
                ],
            ]]);
        }

        return view('brands.index', compact('brands', 'clients'));
    }

    /**
     * Show the form for creating a new brand.
     */
    public function create(Request $request)
    {
        $this->authorize('create', Brand::class);

        $clients = Customer::orderBy('name')->get(['id', 'name', 'company']);
        $selectedClientId = $request->input('client_id');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'clients' => $clients,
                'selected_client_id' => $selectedClientId,
            ]]);
        }

        return view('brands.create', compact('clients', 'selectedClientId'));
    }

    /**
     * Store a newly created brand in storage.
     */
    public function store(StoreBrandRequest $request)
    {
        $this->authorize('create', Brand::class);

        $data = $request->validated();
        $data['customer_id'] = $data['client_id'] ?? ($data['customer_id'] ?? null);
        $data['is_active'] = $request->boolean('is_active', true);
        $data['created_by'] = $request->user()->id;

        if ($request->hasFile('logo')) {
            $data['logo_path'] = $request->file('logo')->store('brands', 'public');
        }

        $brand = Brand::create($data);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Brand '{$brand->name}' created successfully.",
                'data' => ['brand' => $this->contentBrandPayload($brand->load('client')->loadCount('contentPosts'))],
            ], 201);
        }

        return redirect()->route('brands.show', $brand)
            ->with('success', "Brand '{$brand->name}' created successfully.");
    }

    /**
     * Display the specified brand and its social accounts.
     */
    public function show(Brand $brand)
    {
        $this->authorize('view', $brand);

        $brand->load(['client', 'socialAccounts']);
        $recentPosts = $brand->contentPosts()
            ->with(['assignee', 'reviewer'])
            ->latest('scheduled_at')
            ->limit(10)
            ->get();

        $platforms = SocialAccount::PLATFORMS;

        if (request()->wantsJson()) {
            $brand->loadCount('contentPosts');

            return response()->json(['success' => true, 'data' => [
                'brand' => $this->contentBrandPayload($brand),
                'recent_posts' => $recentPosts->map(fn ($post) => $this->contentPostSummary($post))->values(),
                'platforms' => $platforms,
                'abilities' => [
                    'update' => request()->user()->can('update', $brand),
                    'delete' => request()->user()->can('delete', $brand),
                    'create_account' => request()->user()->can('create', SocialAccount::class),
                ],
            ]]);
        }

        return view('brands.show', compact('brand', 'recentPosts', 'platforms'));
    }

    /**
     * Show the form for editing the specified brand.
     */
    public function edit(Brand $brand)
    {
        $this->authorize('update', $brand);

        $clients = Customer::orderBy('name')->get(['id', 'name', 'company']);

        if (request()->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'brand' => $this->contentBrandPayload($brand->load('client')),
                'clients' => $clients,
            ]]);
        }

        return view('brands.edit', compact('brand', 'clients'));
    }

    /**
     * Update the specified brand in storage.
     */
    public function update(UpdateBrandRequest $request, Brand $brand)
    {
        $this->authorize('update', $brand);

        $data = $request->validated();
        $data['customer_id'] = $data['client_id'] ?? ($data['customer_id'] ?? null);
        $data['is_active'] = $request->boolean('is_active');

        if ($request->hasFile('logo')) {
            $data['logo_path'] = $request->file('logo')->store('brands', 'public');
        }

        $brand->update($data);

        if ($brand->wasChanged('customer_id')) {
            $brand->allSocialAccounts()->update(['customer_id' => $brand->customer_id]);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Brand '{$brand->name}' updated successfully.",
                'data' => ['brand' => $this->contentBrandPayload($brand->fresh()->load('client'))],
            ]);
        }

        return redirect()->route('brands.show', $brand)
            ->with('success', "Brand '{$brand->name}' updated successfully.");
    }

    /**
     * Remove the specified brand from storage.
     */
    public function destroy(Brand $brand)
    {
        $this->authorize('delete', $brand);

        $name = $brand->name;
        $brand->delete();

        if (request()->wantsJson()) {
            return response()->json(['success' => true, 'message' => "Brand '{$name}' deleted successfully."]);
        }

        return redirect()->route('brands.index')
            ->with('success', "Brand '{$name}' deleted successfully.");
    }
}
