<?php

namespace App\Http\Controllers;

use App\Gamification\Frames\Services\FrameCollectionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class ProfileController extends Controller
{
    /**
     * Show the user profile
     */
    public function show(Request $request)
    {
        $user = Auth::user();
        $identity = app(FrameCollectionService::class)->summary($user);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'user' => $this->profilePayload($user),
                'identity' => [
                    'frame' => $identity['frame_name'],
                    'rarity' => $identity['rarity_label'],
                    'award' => $identity['award'],
                    'rank' => $identity['rank'],
                    'period' => $identity['period_key'],
                    'achievement_count' => $identity['achievement_count'],
                    'frame_count' => $identity['owned_count'],
                ],
            ]]);
        }

        return view('profile.show', compact('user', 'identity'));
    }

    /**
     * Show the profile edit form
     */
    public function edit()
    {
        $user = Auth::user();
        return view('profile.edit', compact('user'));
    }

    /**
     * Update the user profile
     */
    public function update(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email,' . $user->id],
            'avatar' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp,gif', 'max:5120'],
        ]);

        if ($request->hasFile('avatar')) {
            if ($user->avatar) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($user->avatar);
            }
            $validated['avatar'] = $request->file('avatar')->store('avatars', 'public');
        }

        $user->update($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Profile updated successfully.',
                'data' => ['user' => $this->profilePayload($user->refresh())],
            ]);
        }

        return redirect()->route('profile.show')
            ->with('success', 'Profile updated successfully.');
    }

    /**
     * Update the user password
     */
    public function updatePassword(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Password updated successfully.']);
        }

        return redirect()->route('profile.show')
            ->with('success', 'Password updated successfully.');
    }

    private function profilePayload($user): array
    {
        $roleName = $user->getRoleNames()->first();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'emp_id' => $user->emp_id,
            'avatar_url' => $user->avatar_url,
            'department' => $user->department ? ucfirst($user->department) : null,
            'designation' => $user->designation
                ? ucwords($user->designation)
                : ($roleName ? ucfirst($roleName) : 'Employee'),
            'role' => $roleName ? ucfirst($roleName) : 'Employee',
            'created_at' => $user->created_at?->toIso8601String(),
            'created_at_label' => $user->created_at?->format('M d, Y'),
        ];
    }
}

