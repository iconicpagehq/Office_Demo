<?php

namespace App\Http\Controllers\AppApi;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Models\DeviceToken;
use Illuminate\Http\Request;

class DeviceTokenController extends BaseApiController
{
    use ApiHelpers;

    public function index(Request $request)
    {
        $devices = DeviceToken::where('user_id', $request->user()->id)
            ->latest('last_used_at')
            ->get()
            ->map(fn (DeviceToken $d) => $this->devicePayload($d))
            ->values();

        return $this->sendResponse($devices, 'Registered devices loaded.');
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string|max:512',
            'platform' => 'nullable|in:android,ios,web',
            'device_name' => 'nullable|string|max:120',
            'app_version' => 'nullable|string|max:40',
        ]);

        $device = DeviceToken::updateOrCreate(
            ['token' => trim($validated['token'])],
            [
                'user_id' => $request->user()->id,
                'platform' => $validated['platform'] ?? 'android',
                'device_name' => $validated['device_name'] ?? null,
                'app_version' => $validated['app_version'] ?? null,
                'last_used_at' => now(),
            ]
        );

        return $this->sendResponse($this->devicePayload($device), 'Device token registered.', 201);
    }

    public function unregister(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string|max:512',
        ]);

        $deleted = DeviceToken::where('user_id', $request->user()->id)
            ->where('token', trim($validated['token']))
            ->delete();

        return $this->sendResponse(['deleted' => (bool) $deleted], 'Device token unregistered.');
    }

    public function destroy(Request $request, DeviceToken $deviceToken)
    {
        abort_unless((int) $deviceToken->user_id === (int) $request->user()->id, 404);

        $deviceToken->delete();

        return $this->sendResponse([], 'Device removed.');
    }

    private function devicePayload(DeviceToken $device): array
    {
        return [
            'id' => $device->id,
            'platform' => $device->platform,
            'device_name' => $device->device_name,
            'app_version' => $device->app_version,
            'last_used_at' => $this->iso($device->last_used_at),
            'created_at' => $this->iso($device->created_at),
        ];
    }
}
