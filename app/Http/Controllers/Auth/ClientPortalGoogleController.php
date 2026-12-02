<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rbac\AuditLogger;
use App\Services\ClientPortalAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class ClientPortalGoogleController extends Controller
{
    private const GENERIC_ERROR = 'We could not sign you in with Google. Please contact your administrator or try again.';

    public function __construct(private readonly ClientPortalAccessService $access)
    {
    }

    public function showLoginForm(Request $request)
    {
        if (Auth::check()) {
            $user = Auth::user();

            if ($this->access->canAccess($user)) {
                return redirect()->route('portal.dashboard');
            }

            if (! $this->access->isClientReportingUser($user)) {
                return redirect()->route('dashboard');
            }
        }

        return view('auth.client_portal_login', [
            'oauthAvailable' => $this->oauthIsAvailable(),
        ]);
    }

    public function redirect(Request $request): RedirectResponse
    {
        if (! $this->oauthIsAvailable()) {
            return redirect()->route('portal.login')
                ->withErrors(['email' => 'Google sign-in is currently unavailable.']);
        }

        if ($request->boolean('spa')) {
            $request->session()->put('portal_spa_oauth', true);
        } else {
            $request->session()->forget('portal_spa_oauth');
        }

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (Throwable $exception) {
            Log::warning('Google portal authentication failed.', [
                'exception' => $exception::class,
            ]);

            return $this->failed('provider_error');
        }

        $googleId = trim((string) $googleUser->getId());
        $email = Str::lower(trim((string) $googleUser->getEmail()));
        $raw = $googleUser->getRaw();
        $verified = $raw['email_verified'] ?? false;

        if ($googleId === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || ! in_array($verified, [true, 1, '1', 'true'], true)) {
            return $this->failed('unverified_identity');
        }

        $user = User::query()->where('google_id', $googleId)->first();
        $linked = false;

        if ($user === null) {
            $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        }

        if ($user === null) {
            return $this->failed('not_provisioned');
        }

        if ($user->google_id !== null && $user->google_id !== $googleId) {
            return $this->failed('identity_conflict', $user->getKey());
        }

        if (! $this->access->canAccess($user)) {
            return $this->failed('access_denied', $user->getKey());
        }

        try {
            if ($user->google_id === null) {
                $user->forceFill([
                    'google_id' => $googleId,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ])->save();
                $linked = true;
            }
        } catch (Throwable $exception) {
            Log::error('Google portal identity link failed.', [
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
            ]);

            return $this->failed('link_failed', $user->getKey());
        }

        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();

        AuditLogger::recordAuth('portal_google_login', $user->getKey(), [
            'provider' => 'google',
            'identity_linked' => $linked,
        ]);

        if ($request->session()->pull('portal_spa_oauth')) {
            $token = $user->createToken('portal-spa', ['role:client'])->plainTextToken;

            return redirect()->away(
                rtrim((string) config('app.spa_url'), '/') . '/portal/auth/google/callback?token=' . urlencode($token)
            );
        }

        return redirect()->route('portal.dashboard');
    }

    private function oauthIsAvailable(): bool
    {
        return filter_var(config('services.google.enabled'), FILTER_VALIDATE_BOOLEAN)
            && filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'));
    }

    private function failed(string $reason, ?int $userId = null): RedirectResponse
    {
        AuditLogger::recordAuth('portal_google_login_failed', $userId, [
            'provider' => 'google',
            'reason' => $reason,
        ]);

        if (session()->pull('portal_spa_oauth')) {
            return redirect()->away(
                rtrim((string) config('app.spa_url'), '/') . '/portal/login?error=google'
            );
        }

        return redirect()->route('portal.login')
            ->withErrors(['email' => self::GENERIC_ERROR]);
    }
}
