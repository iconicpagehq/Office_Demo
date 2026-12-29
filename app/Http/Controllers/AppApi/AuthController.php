<?php

namespace App\Http\Controllers\AppApi;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Mail\ResetPasswordOtpMail;
use App\Models\User;
use App\Rbac\AuditLogger;
use App\Services\ClientPortalAccessService;
use App\Services\NotificationFeed;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Token authentication for the Android app.
 *
 * Exactly two roles may sign in: admin and client (the `client_reporting`
 * Spatie role). Every other staff role is rejected, because the app only ships
 * two experiences.
 */
class AuthController extends BaseApiController
{
    use ApiHelpers;

    public function __construct(private readonly ClientPortalAccessService $portalAccess)
    {
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|string|max:191', // email or username
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:100',
        ]);

        $email = strtolower(trim($validated['email']));
        $column = str_contains($email, '@') ? 'email' : 'username';
        $user = User::whereRaw("LOWER({$column}) = ?", [$email])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            AuditLogger::recordAuth('app_login_failed', null, ['email' => $email]);

            return $this->sendError('The provided credentials do not match our records.', [], 401);
        }

        if (! $user->is_active) {
            AuditLogger::recordAuth('app_login_blocked_inactive', $user->getKey(), ['email' => $email]);

            return $this->sendError('Your account has been deactivated. Please contact an administrator.', [], 403);
        }

        $role = $this->resolveRole($user);

        if ($role === null) {
            AuditLogger::recordAuth('app_login_wrong_role', $user->getKey(), ['email' => $email]);

            return $this->sendError('Your account does not have an active workspace role assigned. Please contact an administrator.', [], 403);
        }

        if ($role === 'client' && ! $this->portalAccess->canAccess($user)) {
            return $this->sendError('Your client portal access is not active yet. Please contact your account manager.', [], 403);
        }

        $deviceName = $validated['device_name'] ?? 'android';
        $user->tokens()->where('name', $deviceName)->delete();
        $token = $user->createToken($deviceName, ['role:' . $role]);

        AuditLogger::recordAuth('app_login', $user->getKey(), ['role' => $role]);

        return $this->sendResponse([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'role' => $role,
            'user' => $this->userPayload($user->loadMissing('clientProfile'), true),
            'onboarding_complete' => $role === 'client' ? ($user->clientProfile?->completed_at !== null) : true,
            'home' => $role,
        ], 'Signed in successfully.');
    }

    public function me(Request $request)
    {
        $user = $request->user()->loadMissing('clientProfile');

        $unread = $user->isClientReportingUser() && ! $user->isAdmin()
            ? $user->unreadNotifications()->count()
            : app(NotificationFeed::class)->unreadCount($user);

        return $this->sendResponse([
            'user' => $this->userPayload($user, true),
            'unread_notifications' => $unread,
        ], 'Profile loaded.');
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return $this->sendResponse([], 'Signed out successfully.');
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:30',
        ]);

        $user->forceFill(['name' => $validated['name']])->save();

        if (! $user->isAdmin() && filled($validated['phone'] ?? null)) {
            $profile = $user->clientProfile()->firstOrNew(['user_id' => $user->id]);
            $profile->phone = $validated['phone'];
            $profile->save();
        }

        return $this->sendResponse(
            $this->userPayload($user->fresh()->loadMissing('clientProfile'), true),
            'Profile updated.'
        );
    }

    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return $this->sendError('The current password is incorrect.', [
                'current_password' => ['The current password is incorrect.'],
            ], 422);
        }

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        $currentId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentId, fn ($query) => $query->where('id', '!=', $currentId))->delete();

        AuditLogger::recordAuth('app_password_changed', $user->getKey());

        return $this->sendResponse([], 'Password changed. Other devices have been signed out.');
    }

    public function forgotPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        // Same generic response whether or not the account exists.
        $response = [
            'email' => $email,
            'expires_in' => 900,
        ];

        if (! $user || ! $user->is_active) {
            return $this->sendResponse($response, 'If an account exists for this email, a 6-digit code has been sent.');
        }

        $existing = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        if ($existing && $existing->created_at) {
            $created = Carbon::parse($existing->created_at);
            if ($created->copy()->addSeconds(60)->isFuture()) {
                $response['retry_after'] = max(1, 60 - $created->diffInSeconds(now()));

                return $this->sendResponse($response, 'A code was sent recently. Please wait before requesting another.');
            }
        }

        $otp = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($otp), 'created_at' => now()]
        );

        try {
            Mail::to($user->email)->send(new ResetPasswordOtpMail($user, $otp));
        } catch (\Throwable $e) {
            Log::error('App password reset OTP failed: ' . $e->getMessage());

            return $this->sendError('Unable to send the verification email right now. Please try again.', [], 500);
        }

        AuditLogger::recordAuth('app_password_reset_otp_sent', $user->getKey(), ['email' => $user->email]);

        return $this->sendResponse($response, 'We sent a 6-digit code to ' . $user->email . '. It expires in 15 minutes.');
    }

    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email|exists:users,email',
            'otp' => 'required|string|size:6',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $email = strtolower(trim($validated['email']));
        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (! $record) {
            return $this->sendError('No active reset request found. Please request a new code.', [], 422);
        }

        if (Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return $this->sendError('This code has expired. Please request a new one.', [], 422);
        }

        if (! Hash::check($validated['otp'], $record->token)) {
            return $this->sendError('The code you entered is incorrect.', [], 422);
        }

        $user = User::where('email', $email)->firstOrFail();
        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        DB::table('password_reset_tokens')->where('email', $email)->delete();
        $user->tokens()->delete();

        AuditLogger::recordAuth('app_password_reset_completed', $user->getKey(), ['email' => $user->email]);

        return $this->sendResponse([], 'Your password has been reset. Please sign in with the new password.');
    }

    private function resolveRole(User $user): ?string
    {
        if ($user->isAdmin()) {
            return 'admin';
        }

        if ($user->isClientReportingUser()) {
            return 'client';
        }

        if ($user->roles()->exists()) {
            return 'staff';
        }

        return null;
    }
}