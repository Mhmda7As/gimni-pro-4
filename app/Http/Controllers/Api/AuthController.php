<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLoggerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'This user account is deactivated.'], 403);
        }

        $tokenName = $validated['device_name'] ?? 'excel-client';
        $abilities = match ($user->role) {
            'admin' => ['appointments:read', 'appointments:write', 'finance:read', 'admin:read', 'admin:write'],
            'secretary' => ['appointments:read', 'appointments:write'],
            'accountant' => ['finance:read'],
            default => [],
        };
        $token = $user->createToken($tokenName, $abilities)->plainTextToken;

        AuditLoggerService::log('user_logged_in', $user, null, ['device' => $tokenName], $user->id);

        return response()->json([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Token revoked successfully.']);
    }
}