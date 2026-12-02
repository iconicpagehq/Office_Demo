<?php

namespace App\Http\Controllers\AppApi\Client;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\ClientPortal\OnboardingController as PortalOnboardingController;
use Illuminate\Http\Request;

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
}