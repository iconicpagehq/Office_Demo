<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rbac\AuditLogger;
use App\Services\ClientPortalAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function __construct(private readonly ClientPortalAccessService $portalAccess)
    {
    }

    /**
     * Show the login form
     */
    public function showLoginForm()
    {
        if (Auth::check()) {
            if ($this->portalAccess->canAccess(Auth::user())) {
                return redirect()->route('portal.dashboard');
            }

            return redirect()->route(
                $this->portalAccess->isClientReportingUser(Auth::user()) ? 'portal.login' : 'dashboard'
            );
        }

        if (! view()->exists('auth.login')) {
            $index = public_path('spa/index.html');
            if (is_file($index)) {
                return response(file_get_contents($index), 200, [
                    'Content-Type' => 'text/html; charset=UTF-8',
                ]);
            }

            $spaUrl = rtrim((string) config('app.spa_url'), '/');
            if ($spaUrl !== '') {
                return redirect()->away($spaUrl . '/login');
            }
        }

        return view('auth.login');
    }

    /**
     * Handle login request
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|string|max:191', // email or username
            'password' => 'required',
            'account_type' => 'nullable|in:staff,client',
        ]);

        /*
         | The old implementation pinned `'role' => 'admin'` into the credentials,
         | which locked out every non-admin user. Access is now governed by
         | permissions, so only email + password are matched here. The legacy
         | `admin` middleware is no longer applied to business routes.
         */
        $credentials = [
            str_contains($request->email, '@') ? 'email' : 'username' => $request->email,
            'password' => $request->password,
        ];

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            AuditLogger::recordAuth('login_failed', null, ['email' => $request->email]);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials do not match our records.'],
            ]);
        }

        $user = Auth::user();

        // Deactivated accounts cannot sign in, even with the right password.
        if (! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            AuditLogger::recordAuth('login_blocked_inactive', $user->getKey(), ['email' => $request->email]);

            throw ValidationException::withMessages([
                'email' => ['Your account has been deactivated. Please contact an administrator.'],
            ]);
        }

        // Client reporting users sign in with email + password here too. The
        // `client_portal` middleware sends them to onboarding until complete.
        if ($this->portalAccess->isClientReportingUser($user)) {
            AuditLogger::recordAuth('portal_password_login', $user->getKey());

            $request->session()->regenerate();

            return redirect()->route('portal.dashboard');
        }

        AuditLogger::recordAuth('login', $user->getKey());

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }
}