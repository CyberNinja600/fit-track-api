<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            // Self-registration only creates unaffiliated members. Staff, FitTrack users,
            // roles and provider membership are all granted by an authorised user.
            'role' => ['prohibited'],
            'user_type' => ['prohibited'],
            'service_provider_id' => ['prohibited'],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'user_type' => 'member',
        ]);

        $token = $this->jwtGuard()->login($user);

        return $this->tokenResponse($token, $user, 201);
    }

    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
        ]);

        $identifier = trim($validated['identifier']);
        $user = $this->findUserByIdentifier($identifier);

        if (! $user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        return response()->json([
            'data' => [
                'user_type' => $user->user_type,
                'requires_provider_code' => $user->user_type !== 'member',
            ],
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required_without:email', 'nullable', 'string', 'max:255'],
            'email' => ['required_without:identifier', 'nullable', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'service_provider_code' => ['nullable', 'string', 'max:50'],
        ]);

        $identifier = trim((string) ($validated['identifier'] ?? $validated['email'] ?? ''));
        $user = $this->findUserByIdentifier($identifier);

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if ($user->user_type !== 'member') {
            $providerCode = trim((string) ($validated['service_provider_code'] ?? ''));
            if ($providerCode === '') {
                return response()->json([
                    'message' => 'Provider code is required for non-member accounts.',
                    'errors' => [
                        'service_provider_code' => ['The service provider code field is required.'],
                    ],
                ], 422);
            }

            $actualCode = $user->serviceProvider?->code;
            if (! $actualCode || ! hash_equals(strtoupper($actualCode), strtoupper($providerCode))) {
                return response()->json(['message' => 'Invalid credentials or provider code.'], 401);
            }
        }

        if ($user->is_locked) {
            return response()->json(['message' => 'Your account is locked.'], 403);
        }

        $token = $this->jwtGuard()->login($user);

        return $this->tokenResponse($token, $user);
    }

    private function findUserByIdentifier(string $identifier): ?User
    {
        if ($identifier === '') {
            return null;
        }

        return User::query()
            ->with('serviceProvider')
            ->where('email', $identifier)
            ->orWhere('username', $identifier)
            ->first();
    }

    public function user(): JsonResponse
    {
        return response()->json(['data' => $this->jwtGuard()->user()->toPayload()]);
    }

    public function logout(): JsonResponse
    {
        $this->jwtGuard()->logout();

        return response()->json(['data' => null, 'message' => 'Logged out successfully.']);
    }

    public function refresh(Request $request): JsonResponse
    {
        $validated = $request->validate(['refreshToken' => ['required', 'string']]);
        $newToken = $this->jwtGuard()->setToken($validated['refreshToken'])->refresh();
        $user = $this->jwtGuard()->setToken($newToken)->user();

        if ($user->is_locked) {
            $this->jwtGuard()->setToken($newToken)->invalidate();

            return response()->json(['message' => 'Your account is locked.'], 403);
        }

        return $this->tokenResponse($newToken, $user);
    }

    private function tokenResponse(string $token, User $user, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => [
                'accessToken' => $token,
                // JWT refresh invalidates the old token, so retain the latest token for future refreshes.
                'refreshToken' => $token,
                'expiresIn' => $this->jwtGuard()->factory()->getTTL() * 60,
                'user' => $user->toPayload(),
            ],
        ], $status);
    }

    private function jwtGuard(): JWTGuard
    {
        /** @var JWTGuard $guard */
        $guard = auth('api');

        return $guard;
    }
}
