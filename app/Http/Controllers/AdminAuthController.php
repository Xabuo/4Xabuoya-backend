<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class AdminAuthController extends Controller
{
    // ADMIN LOGIN
    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $admin = Admin::where('email', $validated['email'])->first();

        if (!$admin || !Hash::check($validated['password'], $admin->password)) {
            return response()->json([
                'message' => 'Invalid admin email or password.',
            ], 401);
        }

        $token = $admin->createToken('admin-token')->plainTextToken;

        return response()->json([
            'message' => 'Admin login successful!',
            'admin' => $admin,
            'token' => $token,
        ]);
    }

    // ADMIN LOGOUT
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Admin logout successful!',
        ]);
    }


    // ADMIN: CHANGE PASSWORD
    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        $admin = $request->user();

        if (!Hash::check(
            $validated['current_password'],
            $admin->password
        )) {
            return response()->json([
                'message' => 'Current password is incorrect.',
            ], 422);
        }

        $admin->password = Hash::make(
            $validated['new_password']
        );

        $admin->save();

        return response()->json([
            'message' => 'Password changed successfully.',
        ]);
    }

    // ADMIN: UPDATE PROFILE PHOTO
public function updateAvatar(Request $request)
{
    $request->validate([
        'avatar' => 'required|image|mimes:jpg,jpeg,png,webp|max:2048',
    ]);

    $admin = $request->user();

    if ($admin->profile_photo) {
        Storage::disk('public')->delete($admin->profile_photo);
    }

    $path = $request->file('avatar')->store('admin-avatars', 'public');

    $admin->profile_photo = $path;
    $admin->save();

    return response()->json([
        'message' => 'Profile photo updated successfully.',
        'profile_photo' => asset('storage/' . $path),
    ]);
    }

}