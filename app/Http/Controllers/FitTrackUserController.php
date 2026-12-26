<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;

class FitTrackUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($denied = $this->authorizeActor($actor, [Role::ROLE_SUPER_ADMIN, Role::ROLE_USER])) {
            return $denied;
        }

        $provider = ServiceProvider::fitTrackAdmin();
        if (! $provider) {
            return response()->json(['data' => []]);
        }

        $spId = $request->input('service_provider_id');
        if ($spId !== null && (int) $spId !== $provider->id) {
            return response()->json(['data' => []]);
        }

        $users = User::query()
            ->with('roles')
            ->where('service_provider_id', $provider->id)
            ->where('user_type', 'fittrack_user')
            ->get()
            ->map(fn (User $user): array => $this->formatUser($user))
            ->values();

        return response()->json(['data' => $users]);
    }

    public function show(int $id): JsonResponse
    {
        $actor = $this->actor();
        if ($denied = $this->authorizeActor($actor, [Role::ROLE_SUPER_ADMIN, Role::ROLE_USER])) {
            return $denied;
        }

        $target = $this->findFitTrackUserOrFail($id);

        return response()->json(['data' => $this->formatUser($target->load('roles'))]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($denied = $this->authorizeActor($actor, [Role::ROLE_SUPER_ADMIN, Role::ROLE_USER])) {
            return $denied;
        }

        $provider = ServiceProvider::fitTrackAdmin();
        if (! $provider) {
            return response()->json([
                'message' => 'FitTrack Admin Provider (FTRACK-FTK) does not exist. Run php artisan fittrack:create-superadmin first.',
            ], 422);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'service_provider_id' => ['nullable', 'integer', 'exists:service_providers,id'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string'],
            'user_type' => ['nullable', 'string'],
            'is_locked' => ['boolean', 'nullable'],
        ]);

        if (isset($validated['service_provider_id']) && (int) $validated['service_provider_id'] !== $provider->id) {
            return response()->json([
                'message' => 'FitTrack users can only belong to the FitTrack Admin Provider (FTRACK-FTK).',
            ], 422);
        }

        if (isset($validated['user_type']) && $validated['user_type'] !== 'fittrack_user') {
            return response()->json([
                'message' => 'Only FitTrack Users are allowed in the FitTrack Admin Provider.',
            ], 422);
        }

        if (! empty($validated['is_locked']) && ! $actor->isSuperAdmin()) {
            return response()->json([
                'message' => 'Only a Super Admin can lock or unlock users.',
            ], 403);
        }

        $requestedRoles = $validated['roles'] ?? [];
        if ($error = $this->validateFitTrackRoles($requestedRoles, $actor)) {
            return $error;
        }

        $user = User::create([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'user_type' => 'fittrack_user',
            'service_provider_id' => $provider->id,
            'is_locked' => $validated['is_locked'] ?? false,
            'created_by' => $actor->id,
        ]);

        if (! empty($requestedRoles)) {
            $roleIds = Role::query()->whereIn('role_name', $requestedRoles)->pluck('id')->all();
            if (count($roleIds) !== count(array_unique($requestedRoles))) {
                return response()->json([
                    'message' => 'Roles table is not initialized. Run php artisan fittrack:create-superadmin first.',
                ], 422);
            }
            $user->roles()->sync($roleIds);
        }

        return response()->json([
            'data' => $this->formatUser($user->load('roles')),
            'message' => 'User created.',
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $actor = $this->actor();
        if ($denied = $this->authorizeActor($actor, [Role::ROLE_SUPER_ADMIN, Role::ROLE_USER])) {
            return $denied;
        }

        $provider = ServiceProvider::fitTrackAdmin();
        if (! $provider) {
            return response()->json(['message' => 'FitTrack Admin Provider not found.'], 404);
        }

        $target = User::query()
            ->where('service_provider_id', $provider->id)
            ->where('user_type', 'fittrack_user')
            ->findOrFail($id);

        if ($target->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            return response()->json([
                'message' => 'Non-admin users cannot modify a Super Admin\'s details or password.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'username' => ['sometimes', 'string', 'max:255', 'unique:users,username,'.$target->id],
            'email' => ['sometimes', 'string', 'email', 'max:255', 'unique:users,email,'.$target->id],
            'password' => ['sometimes', 'string', 'min:6'],
            'service_provider_id' => ['sometimes', 'integer', 'exists:service_providers,id'],
            'user_type' => ['sometimes', 'string'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string'],
            'is_locked' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['service_provider_id']) && (int) $validated['service_provider_id'] !== $provider->id) {
            return response()->json([
                'message' => 'FitTrack users can only belong to the FitTrack Admin Provider (FTRACK-FTK).',
            ], 422);
        }

        if (isset($validated['user_type']) && $validated['user_type'] !== 'fittrack_user') {
            return response()->json([
                'message' => 'Only FitTrack Users are allowed in the FitTrack Admin Provider.',
            ], 422);
        }

        if (array_key_exists('is_locked', $validated)) {
            if (! $actor->isSuperAdmin()) {
                return response()->json([
                    'message' => 'Only a Super Admin can lock or unlock users.',
                ], 403);
            }

            if ($validated['is_locked'] && $actor->id === $target->id) {
                return response()->json([
                    'message' => 'You cannot lock your own account.',
                ], 422);
            }
        }

        if (array_key_exists('roles', $validated)) {
            if ($error = $this->validateFitTrackRoles($validated['roles'], $actor)) {
                return $error;
            }
        }

        $attributes = Arr::except($validated, ['roles', 'service_provider_id', 'user_type']);
        if (array_key_exists('password', $attributes)) {
            $attributes['password'] = Hash::make($attributes['password']);
        }

        $target->update($attributes);

        if (array_key_exists('roles', $validated)) {
            $uniqueRoles = array_values(array_unique($validated['roles']));
            $roleIds = Role::query()->whereIn('role_name', $uniqueRoles)->pluck('id')->all();
            if (count($roleIds) !== count($uniqueRoles)) {
                return response()->json([
                    'message' => 'Roles table is not initialized. Run php artisan fittrack:create-superadmin first.',
                ], 422);
            }
            $target->roles()->sync($roleIds);
        }

        return response()->json([
            'data' => $this->formatUser($target->fresh()->load('roles')),
            'message' => 'User updated.',
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $actor = $this->actor();
        if ($denied = $this->authorizeActor($actor, [Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        $target = $this->findFitTrackUserOrFail($id);
        if ($actor->id === $target->id) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422);
        }

        $target->delete();

        return response()->json(['message' => 'User deleted.']);
    }

    public function lock(int $id): JsonResponse
    {
        $actor = $this->actor();
        if ($denied = $this->authorizeActor($actor, [Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        $target = $this->findFitTrackUserOrFail($id);
        if ($actor->id === $target->id) {
            return response()->json(['message' => 'You cannot lock your own account.'], 422);
        }

        $target->update(['is_locked' => true]);

        return response()->json(['message' => 'User locked.']);
    }

    public function unlock(int $id): JsonResponse
    {
        $actor = $this->actor();
        if ($denied = $this->authorizeActor($actor, [Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        $target = $this->findFitTrackUserOrFail($id);
        $target->update(['is_locked' => false]);

        return response()->json(['message' => 'User unlocked.']);
    }

    /**
     * @param  list<string>  $allowedRoles
     */
    private function authorizeActor(?User $actor, array $allowedRoles): ?JsonResponse
    {
        if (! $actor || ! $actor->isFitTrackAdminUser() || ! $actor->hasAnyRole($allowedRoles)) {
            return response()->json([
                'message' => 'Unauthorized. Insufficient FitTrack Admin Provider permissions.',
            ], 403);
        }

        return null;
    }

    /**
     * @param  list<string>  $roles
     */
    private function validateFitTrackRoles(array $roles, User $actor): ?JsonResponse
    {
        $invalidRoles = array_values(array_diff($roles, Role::fitTrackRoleNames()));
        if (! empty($invalidRoles)) {
            return response()->json([
                'message' => 'Invalid role(s) for FitTrack Admin Provider: '.implode(', ', $invalidRoles).'. Allowed roles: '.implode(', ', Role::fitTrackRoleNames()).'.',
            ], 422);
        }

        if (in_array(Role::ROLE_SUPER_ADMIN, $roles, true) && ! $actor->isSuperAdmin()) {
            return response()->json([
                'message' => 'Only a Super Admin can assign the Super Admin role.',
            ], 403);
        }

        return null;
    }

    private function findFitTrackUserOrFail(int $id): User
    {
        $provider = ServiceProvider::fitTrackAdmin();

        return User::query()
            ->where('service_provider_id', $provider?->id)
            ->where('user_type', 'fittrack_user')
            ->findOrFail($id);
    }

    private function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'user_type' => $user->user_type,
            'service_provider_id' => $user->service_provider_id,
            'is_locked' => (bool) $user->is_locked,
            'created_by' => $user->created_by,
            'roles' => $user->roleNames(),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
        ];
    }
}
