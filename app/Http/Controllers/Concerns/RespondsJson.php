<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * Lets a controller serve the React SPA (JSON) and Blade (redirect) from the
 * same action, so logic never has to be duplicated between the two surfaces.
 */
trait RespondsJson
{
    protected function jsonOrRedirect(Request $request, string $message, array $extra = [], ?string $redirect = null)
    {
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'message' => $message] + $extra);
        }

        $response = $redirect ? redirect($redirect) : back();

        return $response->with('success', $message);
    }
}