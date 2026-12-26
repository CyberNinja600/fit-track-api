<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class MemberController extends Controller
{
    private const CREATE = [Role::ROLE_MEMBER_ADMIN, Role::ROLE_CREATE_MEMBER];

    private const ADD = [Role::ROLE_MEMBER_ADMIN, Role::ROLE_ADD_MEMBER];

    private const REMOVE = [Role::ROLE_MEMBER_ADMIN, Role::ROLE_REMOVE_MEMBER];

    private const ASSIGN_TRAINER = [Role::ROLE_MEMBER_ADMIN, Role::ROLE_ASSIGN_TRAINER];

    private const VIEW = [
        Role::ROLE_MEMBER_ADMIN, Role::ROLE_CREATE_MEMBER, Role::ROLE_ADD_MEMBER, Role::ROLE_REMOVE_MEMBER,
        Role::ROLE_ASSIGN_TRAINER, Role::ROLE_TRAINER, Role::ROLE_ASSIGN_PROGRAM, Role::ROLE_ASSIGN_SUB_TRAINER,
    ];

    public function index(Request $request): JsonResponse
    {
        $spId = $this->listingProviderId($request->input('service_provider_id'), self::VIEW);

        $members = User::with(['serviceProvider', 'trainers:id,name'])
            ->where('user_type', 'member')
            ->when($spId, fn ($q) => $q->where('service_provider_id', $spId))
            ->get();

        return response()->json(['data' => $members->map(fn (User $member): array => [
            ...$member->toPayload(),
            'trainers' => $member->trainers->map(fn (User $trainer): array => [
                'id' => (string) $trainer->id,
                'name' => $trainer->name,
                'is_primary' => (bool) $trainer->pivot->is_primary,
            ]),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'service_provider_id' => ['required', 'integer', 'exists:service_providers,id'],
        ]);

        $spId = (int) $validated['service_provider_id'];
        $this->authorizeProvider($spId, self::CREATE);

        if (ServiceProvider::query()->findOrFail($spId)->isFitTrackAdmin()) {
            return response()->json([
                'message' => 'Only FitTrack Users are allowed in the FitTrack Admin Provider.',
            ], 422);
        }

        $user = User::create([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'user_type' => 'member',
            'service_provider_id' => $spId,
            'created_by' => $this->actor()->id,
        ]);

        return response()->json(['data' => $user->toPayload(), 'message' => 'Member created.'], 201);
    }

    public function addToProvider(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required_without:identifier', 'integer', 'exists:users,id'],
            'identifier' => ['required_without:user_id', 'string', 'max:255'],
            'service_provider_id' => ['required', 'integer', 'exists:service_providers,id'],
        ]);

        $spId = (int) $validated['service_provider_id'];
        $this->authorizeProvider($spId, self::ADD);

        if (ServiceProvider::query()->findOrFail($spId)->isFitTrackAdmin()) {
            return response()->json([
                'message' => 'Members cannot be added to the FitTrack Admin Provider.',
            ], 422);
        }

        $user = User::where('user_type', 'member')
            ->when(
                isset($validated['user_id']),
                fn ($q) => $q->whereKey($validated['user_id']),
                fn ($q) => $q->where(fn ($w) => $w
                    ->where('username', $validated['identifier'] ?? null)
                    ->orWhere('email', $validated['identifier'] ?? null))
            )
            ->firstOrFail();

        $belongsElsewhere = $user->service_provider_id !== null && (int) $user->service_provider_id !== $spId;
        if ($belongsElsewhere && ! $this->actor()->isFitTrackAdminUser()) {
            return response()->json([
                'message' => 'This member belongs to another provider and must be removed there first.',
            ], 422);
        }

        if ($belongsElsewhere) {
            $user->trainers()->detach();
        }
        $user->update(['service_provider_id' => $spId]);

        return response()->json(['data' => $user->toPayload(), 'message' => 'Member added to provider.']);
    }

    public function removeFromProvider(Request $request): JsonResponse
    {
        $validated = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $user = $this->memberFor((int) $validated['user_id'], self::REMOVE);
        $user->trainers()->detach();
        $user->update(['service_provider_id' => null]);

        return response()->json(['message' => 'Member removed from provider.']);
    }

    public function assignTrainer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:users,id'],
            'trainer_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $member = $this->memberFor((int) $validated['member_id'], self::ASSIGN_TRAINER);
        $trainer = User::findOrFail($validated['trainer_id']);

        if (
            $trainer->user_type !== 'staff'
            || (int) $trainer->service_provider_id !== (int) $member->service_provider_id
            || ! $trainer->hasRole(Role::ROLE_TRAINER)
        ) {
            return response()->json([
                'message' => 'The trainer must be a staff member of the same provider with the Trainer role.',
            ], 422);
        }

        // A member has one primary trainer; replace any previous one.
        $previous = $member->trainers()->wherePivot('is_primary', true)->pluck('users.id');
        $member->trainers()->detach($previous->push($trainer->id)->all());
        $member->trainers()->attach($trainer->id, ['is_primary' => true]);

        return response()->json(['message' => 'Trainer assigned.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->memberFor($id, [Role::ROLE_MEMBER_ADMIN])->delete();

        return response()->json(['message' => 'Member deleted.']);
    }

    /**
     * @param  list<string>  $roles
     */
    private function memberFor(int $id, array $roles): User
    {
        $member = User::where('user_type', 'member')->findOrFail($id);
        $this->authorizeProvider($member->service_provider_id, $roles);

        return $member;
    }
}
