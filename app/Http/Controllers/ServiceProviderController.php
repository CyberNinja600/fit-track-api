<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceProviderController extends Controller
{
    public function index(): JsonResponse
    {
        if ($denied = $this->authorizeActor([Role::ROLE_SERVICE_PROVIDER_ADMIN, Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        return response()->json(['data' => ServiceProvider::all()]);
    }

    public function show(int $id): JsonResponse
    {
        if ($denied = $this->authorizeActor([Role::ROLE_SERVICE_PROVIDER_ADMIN, Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        return response()->json(['data' => ServiceProvider::findOrFail($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeActor([Role::ROLE_SERVICE_PROVIDER_ADMIN, Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', 'unique:service_providers,code'],
            'type' => ['sometimes', 'string', 'in:'.ServiceProvider::TYPE_REGULAR.','.ServiceProvider::TYPE_FITTRACK_ADMIN],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_diet_enabled' => ['boolean'],
            'is_billing_enabled' => ['boolean'],
        ]);

        if (($validated['type'] ?? ServiceProvider::TYPE_REGULAR) === ServiceProvider::TYPE_FITTRACK_ADMIN) {
            return response()->json([
                'message' => 'Only one FitTrack Admin Provider (FitTrack / FTRACK-FTK) is allowed and cannot be created via this endpoint.',
            ], 422);
        }

        if (strtoupper($validated['code']) === ServiceProvider::FITTRACK_ADMIN_CODE) {
            return response()->json([
                'message' => 'Provider code FTRACK-FTK is reserved for the FitTrack Admin Provider.',
            ], 422);
        }

        $validated['type'] = ServiceProvider::TYPE_REGULAR;
        $provider = ServiceProvider::create($validated);

        return response()->json(['data' => $provider, 'message' => 'Service provider created.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->authorizeActor([Role::ROLE_SERVICE_PROVIDER_ADMIN, Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        $provider = ServiceProvider::findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'code' => ['sometimes', 'string', 'max:50', 'unique:service_providers,code,'.$provider->id],
            'type' => ['sometimes', 'string', 'in:'.ServiceProvider::TYPE_REGULAR.','.ServiceProvider::TYPE_FITTRACK_ADMIN],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_diet_enabled' => ['sometimes', 'boolean'],
            'is_billing_enabled' => ['sometimes', 'boolean'],
        ]);

        if ($provider->isFitTrackAdmin()) {
            if (
                (array_key_exists('type', $validated) && $validated['type'] !== ServiceProvider::TYPE_FITTRACK_ADMIN)
                || (array_key_exists('code', $validated) && $validated['code'] !== ServiceProvider::FITTRACK_ADMIN_CODE)
                || (array_key_exists('name', $validated) && $validated['name'] !== ServiceProvider::FITTRACK_ADMIN_NAME)
            ) {
                return response()->json([
                    'message' => 'The FitTrack Admin Provider type, name, and code cannot be changed.',
                ], 422);
            }

            if (! empty($validated['is_diet_enabled']) || ! empty($validated['is_billing_enabled'])) {
                return response()->json([
                    'message' => 'Services (diet, billing) cannot be enabled on the FitTrack Admin Provider.',
                ], 422);
            }
        } else {
            if (($validated['type'] ?? null) === ServiceProvider::TYPE_FITTRACK_ADMIN) {
                return response()->json([
                    'message' => 'A regular service provider cannot be converted into the FitTrack Admin Provider.',
                ], 422);
            }

            if (array_key_exists('code', $validated) && strtoupper($validated['code']) === ServiceProvider::FITTRACK_ADMIN_CODE) {
                return response()->json([
                    'message' => 'Provider code FTRACK-FTK is reserved for the FitTrack Admin Provider.',
                ], 422);
            }
        }

        $provider->update($validated);

        return response()->json(['data' => $provider, 'message' => 'Service provider updated.']);
    }

    public function destroy(int $id): JsonResponse
    {
        if ($denied = $this->authorizeActor([Role::ROLE_SUPER_ADMIN])) {
            return $denied;
        }

        $provider = ServiceProvider::findOrFail($id);
        if ($provider->isFitTrackAdmin()) {
            return response()->json([
                'message' => 'The FitTrack Admin Provider cannot be deleted.',
            ], 422);
        }

        $provider->delete();

        return response()->json(['message' => 'Service provider deleted.']);
    }

    /**
     * @param  list<string>  $allowedRoles
     */
    private function authorizeActor(array $allowedRoles): ?JsonResponse
    {
        /** @var User|null $actor */
        $actor = auth('api')->user();

        if (! $actor || ! $actor->isFitTrackAdminUser() || ! $actor->hasAnyRole($allowedRoles)) {
            return response()->json([
                'message' => 'Unauthorized. Service Provider Admin or Super Admin role required.',
            ], 403);
        }

        return null;
    }
}
