<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\ServiceProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProviderConfigController extends Controller
{
    public function show(int $id): JsonResponse
    {
        $this->authorizeProvider($id, [Role::ROLE_PROVIDER_CONFIG]);

        return response()->json(['data' => ServiceProvider::findOrFail($id)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        // Only a Super Admin passes this for the FitTrack Admin Provider.
        $this->authorizeProvider($id, [Role::ROLE_PROVIDER_CONFIG]);
        $provider = ServiceProvider::findOrFail($id);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($provider->isFitTrackAdmin()) {
            if (array_key_exists('name', $validated) && $validated['name'] !== ServiceProvider::FITTRACK_ADMIN_NAME) {
                return response()->json([
                    'message' => 'The FitTrack Admin Provider name cannot be changed.',
                ], 422);
            }
        }

        $provider->update($validated);

        return response()->json(['data' => $provider, 'message' => 'Provider config updated.']);
    }
}
