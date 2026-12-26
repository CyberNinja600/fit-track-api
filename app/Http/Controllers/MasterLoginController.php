<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;

class MasterLoginController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        /** @var JWTGuard $guard */
        $guard = auth('api');
        /** @var User|null $actor */
        $actor = $guard->user();

        if (! $actor || ! $actor->isFitTrackAdminUser() || ! $actor->hasAnyRole([Role::ROLE_MASTER_LOGIN, Role::ROLE_SUPER_ADMIN])) {
            return response()->json(['message' => 'Unauthorized. Master login role required.'], 403);
        }

        $validated = $request->validate([
            'service_provider_code' => ['required', 'string'],
            'username' => ['required', 'string'],
        ]);

        $provider = ServiceProvider::where('code', $validated['service_provider_code'])->first();
        if (! $provider) {
            return response()->json(['message' => 'Provider not found.'], 404);
        }

        $targetUser = User::where('service_provider_id', $provider->id)
            ->where('username', $validated['username'])
            ->first();

        if (! $targetUser) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        if ($targetUser->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            return response()->json(['message' => 'Non-admin users cannot master-login as a Super Admin.'], 403);
        }

        if ($targetUser->is_locked) {
            return response()->json(['message' => 'Target user account is locked.'], 403);
        }

        $token = $guard->login($targetUser);

        return response()->json([
            'data' => [
                'accessToken' => $token,
                'refreshToken' => $token,
                'expiresIn' => $guard->factory()->getTTL() * 60,
                'user' => $targetUser->toPayload(),
            ],
        ]);
    }
}
