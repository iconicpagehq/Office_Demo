<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Placeholder for future settings. Admin only, no behaviour yet.
 */
class SettingsController extends Controller
{
    use AuthorizesByPermission;

    public function index(Request $request)
    {
        $this->authorizePermission('settings.view');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'abilities' => [
                    'view' => true,
                ],
            ]]);
        }

        return view('admin.settings.index');
    }
}