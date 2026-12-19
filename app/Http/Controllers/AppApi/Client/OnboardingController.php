<?php

namespace App\Http\Controllers\AppApi\Client;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\ClientPortal\OnboardingController as PortalOnboardingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class OnboardingController extends BaseApiController
{
    use ApiHelpers;

    public function __construct(private readonly PortalOnboardingController $onboarding)
    {
    }

    public function show(Request $request)
    {
        return $this->sendResponse(
            $this->onboarding->options($request->user()),
            'Onboarding form loaded.'
        );
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $alreadyComplete = $user->clientProfile?->completed_at !== null;

        $this->onboarding->persist($request, $user, markComplete: true);

        $user->refresh()->load('clientProfile');

        return $this->sendResponse(
            $this->userPayload($user, true),
            $alreadyComplete ? 'Profile updated.' : 'Onboarding completed.'
        );
    }

    public function update(Request $request)
    {
        $user = $request->user();

        $this->onboarding->persist($request, $user, markComplete: false);

        $user->refresh()->load('clientProfile');

        return $this->sendResponse($this->userPayload($user, true), 'Profile updated.');
    }

    public function saveDraft(Request $request)
    {
        $profile = $this->onboarding->persistDraft($request, $request->user());

        return $this->sendResponse([
            'current_step' => (int) ($profile->current_step ?? 0),
            'updated_at' => $profile->updated_at?->toIso8601String(),
        ], 'Onboarding draft saved.');
    }

    public function uploadLogo(Request $request)
    {
        $request->validate([
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:5120'],
        ]);

        $user = $request->user();
        $path = $request->file('logo')->store("client-logos/{$user->id}", 'public');
        $filename = basename($path);

        return $this->sendResponse([
            'path' => $path,
            'url' => "/api/v1/client/onboarding/logo/{$user->id}/{$filename}",
            'filename' => $request->file('logo')->getClientOriginalName(),
        ], 'Logo uploaded.');
    }

    public function showLogo(int $user, string $filename)
    {
        $path = "client-logos/{$user}/{$filename}";
        abort_unless(Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->response($path);
    }
}