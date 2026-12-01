<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        // The email whatever its case (admin@kaidNews.com = admin@kaidnews.com)
        $user = User::findByEmail($credentials['email']);
        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            return response()->json(['status' => 'error', 'message' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة'], 401);
        }
        if ($user->status === 'suspended') {
            return response()->json(['status' => 'error', 'message' => 'هذا الحساب موقوف'], 403);
        }

        $user->load(['role', 'documents']);
        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'User logged in successfully',
            'data' => [
                'user' => $user,
                // Their own permissions, when they have some, in place of the role's
                'role' => $user->effectiveRole(),
                'token' => $token,
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['status' => 'success', 'message' => 'User logged out successfully']);
    }

    public function user(Request $request)
    {
        $user = $request->user()->load(['role', 'documents']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => $user,
                'role' => $user->effectiveRole(),
            ],
        ]);
    }
}
