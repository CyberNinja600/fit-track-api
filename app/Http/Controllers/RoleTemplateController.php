<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\RoleTemplate;
use App\Models\ServiceProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleTemplateController extends Controller
{
    private const MANAGE = [Role::ROLE_PROVIDER_ADMIN, Role::ROLE_ROLE_TEMPLATE];

    public function index(Request $request): JsonResponse
    {
        $spId = $this->listingProviderId(
            $request->input('service_provider_id'),
            [...self::MANAGE, Role::ROLE_ASSIGN_USER_ROLE, Role::ROLE_CREATE_STAFF]
        );
        $q = RoleTemplate::query();
        if ($spId) {
            $q->where('service_provider_id', $spId);
        }

        return response()->json(['data' => $q->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'service_provider_id' => ['required', 'integer', 'exists:service_providers,id'],
            'name' => ['required', 'string', 'max:255'],
            'roles' => ['required', 'array'],
            'roles.*' => ['string'],
        ]);

        $this->authorizeProvider((int) $validated['service_provider_id'], self::MANAGE);

        $provider = ServiceProvider::query()->findOrFail($validated['service_provider_id']);
        if ($provider->isFitTrackAdmin()) {
            return response()->json([
                'message' => 'Role templates cannot be created for the FitTrack Admin Provider.',
            ], 422);
        }

        if ($error = $this->rejectInvalidRoles($validated['roles'])) {
            return $error;
        }

        $creator = auth('api')->user();
        $template = RoleTemplate::create([
            'service_provider_id' => $validated['service_provider_id'],
            'name' => $validated['name'],
            'roles' => $validated['roles'],
            'created_by' => $creator?->id,
        ]);

        return response()->json(['data' => $template, 'message' => 'Role template created.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $template = RoleTemplate::findOrFail($id);
        $this->authorizeProvider((int) $template->service_provider_id, self::MANAGE);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string'],
        ]);

        if (array_key_exists('roles', $validated)) {
            if ($error = $this->rejectInvalidRoles($validated['roles'])) {
                return $error;
            }
        }

        $template->update($validated);

        return response()->json(['data' => $template, 'message' => 'Role template updated.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $template = RoleTemplate::findOrFail($id);
        $this->authorizeProvider((int) $template->service_provider_id, self::MANAGE);
        $template->delete();

        return response()->json(['message' => 'Role template deleted.']);
    }

    /**
     * @param  list<string>  $roles
     */
    private function rejectInvalidRoles(array $roles): ?JsonResponse
    {
        $disallowed = array_values(array_diff($roles, Role::regularRoleNames()));
        if (! empty($disallowed)) {
            return response()->json([
                'message' => 'Role(s) cannot be used in role templates: '.implode(', ', $disallowed).'.',
            ], 422);
        }

        return null;
    }
}
