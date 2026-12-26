<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;

class StaffController extends Controller
{
    private const CREATE = [Role::ROLE_PROVIDER_ADMIN, Role::ROLE_CREATE_STAFF];

    private const ASSIGN = [Role::ROLE_PROVIDER_ADMIN, Role::ROLE_ASSIGN_USER_ROLE];

    private const RESET = [Role::ROLE_PROVIDER_ADMIN, Role::ROLE_RESET_USER_PASSWORD];

    private const LOCK = [Role::ROLE_PROVIDER_ADMIN, Role::ROLE_LOCK_UNLOCK_USER];

    public function index(Request $request): JsonResponse
    {
        $spId = $this->listingProviderId(
            $request->input('service_provider_id'),
            [...self::CREATE, ...self::ASSIGN, ...self::RESET, ...self::LOCK]
        );

        $users = User::with(['roles', 'serviceProvider'])
            ->where('user_type', 'staff')
            ->when($spId, fn ($q) => $q->where('service_provider_id', $spId))
            ->get();

        return response()->json(['data' => $users->map->toPayload()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'service_provider_id' => ['required', 'integer', 'exists:service_providers,id'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string'],
        ]);

        $spId = (int) $validated['service_provider_id'];
        $this->authorizeProvider($spId, self::CREATE);
        if (! empty($validated['roles'])) {
            $this->authorizeProvider($spId, self::ASSIGN);
        }

        if (ServiceProvider::query()->findOrFail($spId)->isFitTrackAdmin()) {
            return response()->json([
                'message' => 'Only FitTrack Users are allowed in the FitTrack Admin Provider.',
            ], 422);
        }

        if ($error = $this->rejectInvalidRoles($validated['roles'] ?? [])) {
            return $error;
        }

        $user = User::create([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'user_type' => 'staff',
            'service_provider_id' => $spId,
            'created_by' => $this->actor()->id,
        ]);

        if (! empty($validated['roles'])) {
            $user->roles()->sync(Role::whereIn('role_name', $validated['roles'])->pluck('id'));
        }

        return response()->json(['data' => $user->toPayload(), 'message' => 'Staff created.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'string', 'email', 'max:255', 'unique:users,email,'.$id],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string'],
            'is_locked' => ['sometimes', 'boolean'],
        ]);

        // Each kind of change needs its own permission.
        $user = $this->staffFor($id, [...self::CREATE, ...self::ASSIGN, ...self::LOCK]);
        $spId = $user->service_provider_id;

        if (isset($validated['name']) || isset($validated['email'])) {
            $this->authorizeProvider($spId, self::CREATE);
        }

        if (array_key_exists('roles', $validated)) {
            $this->authorizeProvider($spId, self::ASSIGN);
            abort_if($this->actor()->id === $user->id, 403, 'You cannot change your own roles.');
            if ($error = $this->rejectInvalidRoles($validated['roles'])) {
                return $error;
            }
        }

        if (array_key_exists('is_locked', $validated)) {
            $this->authorizeProvider($spId, self::LOCK);
            abort_if($validated['is_locked'] && $this->actor()->id === $user->id, 422, 'You cannot lock your own account.');
        }

        $user->update(Arr::except($validated, ['roles']));

        if (array_key_exists('roles', $validated)) {
            $user->roles()->sync(Role::whereIn('role_name', $validated['roles'])->pluck('id'));
        }

        return response()->json(['data' => $user->toPayload(), 'message' => 'Staff updated.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $user = $this->staffFor($id, [Role::ROLE_PROVIDER_ADMIN]);
        abort_if($this->actor()->id === $user->id, 422, 'You cannot delete your own account.');
        $user->delete();

        return response()->json(['message' => 'Staff deleted.']);
    }

    public function lock(int $id): JsonResponse
    {
        $user = $this->staffFor($id, self::LOCK);
        abort_if($this->actor()->id === $user->id, 422, 'You cannot lock your own account.');
        $user->update(['is_locked' => true]);

        return response()->json(['message' => 'Staff locked.']);
    }

    public function unlock(int $id): JsonResponse
    {
        $this->staffFor($id, self::LOCK)->update(['is_locked' => false]);

        return response()->json(['message' => 'Staff unlocked.']);
    }

    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['password' => ['required', 'string', 'min:6']]);
        $this->staffFor($id, self::RESET)->update(['password' => Hash::make($validated['password'])]);

        return response()->json(['message' => 'Password reset.']);
    }

    /**
     * @param  list<string>  $roles
     */
    private function staffFor(int $id, array $roles): User
    {
        $user = User::where('user_type', 'staff')->findOrFail($id);
        $this->authorizeProvider($user->service_provider_id, $roles);

        return $user;
    }

    /**
     * @param  list<string>  $roles
     */
    private function rejectInvalidRoles(array $roles): ?JsonResponse
    {
        $disallowed = array_values(array_diff($roles, Role::regularRoleNames()));
        if (! empty($disallowed)) {
            return response()->json([
                'message' => 'Role(s) cannot be assigned to service provider staff: '.implode(', ', $disallowed).'.',
            ], 422);
        }

        return null;
    }
}
