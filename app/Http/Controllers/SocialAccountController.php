<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SerializesContent;
use App\Http\Requests\StoreSocialAccountRequest;
use App\Http\Requests\UpdateSocialAccountRequest;
use App\Models\Brand;
use App\Models\SocialAccount;

class SocialAccountController extends Controller
{
    use SerializesContent;
    /**
     * Store a newly created social account under a brand.
     */
    public function store(StoreSocialAccountRequest $request)
    {
        $this->authorize('create', SocialAccount::class);

        $data = $request->validated();
        $brand = Brand::findOrFail($data['brand_id']);

        // Set client_id from the brand
        $data['customer_id'] = $brand->customer_id;
        $data['client_id'] = $brand->customer_id;
        $data['connection_status'] = $data['connection_status'] ?? 'connected';
        $data['created_by'] = $request->user()->id;

        $account = SocialAccount::create($data);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Social account '{$account->account_name}' ({$account->platformLabel()}) added successfully.",
                'data' => ['account' => $this->contentSocialAccountPayload($account)],
            ], 201);
        }

        return redirect()->route('brands.show', $brand)
            ->with('success', "Social account '{$account->account_name}' ({$account->platformLabel()}) added successfully.");
    }

    /**
     * Update the specified social account.
     */
    public function update(UpdateSocialAccountRequest $request, SocialAccount $socialAccount)
    {
        $this->authorize('update', $socialAccount);

        $data = $request->validated();
        $socialAccount->update($data);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Social account '{$socialAccount->account_name}' updated successfully.",
                'data' => ['account' => $this->contentSocialAccountPayload($socialAccount->fresh())],
            ]);
        }

        return redirect()->route('brands.show', $socialAccount->brand_id)
            ->with('success', "Social account '{$socialAccount->account_name}' updated successfully.");
    }

    /**
     * Remove the specified social account.
     */
    public function destroy(SocialAccount $socialAccount)
    {
        $this->authorize('delete', $socialAccount);

        $brandId = $socialAccount->brand_id;
        $name = $socialAccount->account_name;
        $socialAccount->delete();

        if (request()->wantsJson()) {
            return response()->json(['success' => true, 'message' => "Social account '{$name}' disconnected/deleted successfully."]);
        }

        return redirect()->route('brands.show', $brandId)
            ->with('success', "Social account '{$name}' disconnected/deleted successfully.");
    }
}
