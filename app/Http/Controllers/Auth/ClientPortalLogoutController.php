<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rbac\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ClientPortalLogoutController extends Controller
{
    public function logout(Request $request)
    {
        AuditLogger::recordAuth('portal_logout', Auth::id());

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }
}
