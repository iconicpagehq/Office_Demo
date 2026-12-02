<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Services\ClientPortalQueryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SocialPostController extends Controller
{
    public function index(Request $request, ClientPortalQueryService $portal): View
    {
        $validated = $request->validate([
            'customer' => 'nullable',
            'search' => 'nullable|string|max:100',
            'platform' => ['nullable', Rule::in(array_keys(SocialAccount::PLATFORMS))],
            'status' => 'nullable|in:scheduled,published',
            'sort' => 'nullable|in:newest,oldest',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $user = $request->user();
        $customers = $portal->eligibleCustomers($user);
        $customerId = $portal->resolveCustomerId($user, $validated['customer'] ?? null);

        $posts = $portal->socialPosts($user, $customerId, $validated)
            ->paginate(12)
            ->withQueryString();

        return view('client_portal.social.index', [
            'customers' => $customers,
            'customerId' => $customerId,
            'posts' => $posts,
            'platforms' => SocialAccount::PLATFORMS,
            'filters' => $validated,
        ]);
    }

    public function show(Request $request, int $post, ClientPortalQueryService $portal): View
    {
        $post = $portal->findSocialPost($request->user(), $post);

        return view('client_portal.social.show', [
            'post' => $post,
        ]);
    }
}
