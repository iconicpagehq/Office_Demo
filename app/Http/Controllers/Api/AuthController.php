<?php

namespace App\Http\Controllers\Api;

use App\Rbac\AuditLogger;
use App\Services\ClientPortalAccessService;
use App\Support\SpaContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends BaseApiController
{
    public function __construct(private readonly ClientPortalAccessService $portalAccess)
    {
    }

    /**
     * Issue a Sanctum token for the standalone SPA.
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (! Auth::attempt($request->only('email', 'password'))) {
            AuditLogger::recordAuth('api_login_failed', null, ['email' => $request->email]);

            return $this->sendError('Unauthorised.', [
                'email' => ['The provided credentials do not match our records.'],
            ], 401);
        }

        $user = Auth::user();

        if (! $user->is_active) {
            Auth::logout();
            AuditLogger::recordAuth('api_login_blocked_inactive', $user->getKey(), ['email' => $request->email]);

            return $this->sendError('Account inactive.', [
                'email' => ['Your account has been deactivated. Please contact an administrator.'],
            ], 403);
        }

        if ($this->portalAccess->isClientReportingUser($user)) {
            Auth::logout();

            return $this->sendError('Client portal only.', [
                'email' => ['Please sign in through the client portal.'],
            ], 403);
        }

        AuditLogger::recordAuth('api_login', $user->getKey());

        return $this->sendResponse([
            'token' => $user->createToken('spa')->plainTextToken,
            'user' => SpaContext::userPayload($user),
            // Kept for older consumers of this endpoint.
            'name' => $user->name,
            'id' => $user->id,
            'role' => $user->role,
        ], 'User login successfully.');
    }

    /**
     * Revoke the token used for this request.
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return $this->sendResponse([], 'User logged out successfully.');
    }
}