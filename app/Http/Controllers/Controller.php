<?php

namespace App\Http\Controllers;

use App\Models\User;

abstract class Controller
{
    protected function actor(): User
    {
        /** @var User $user */
        $user = auth('api')->user();

        return $user;
    }

    /**
     * @param  list<string>  $roles
     */
    protected function authorizeProvider(?int $providerId, array $roles): void
    {
        abort_unless(
            $this->actor()->canActOnProvider($providerId, $roles),
            403,
            'You do not have permission to perform this action for this service provider.'
        );
    }

    /**
     * Resolve which provider a listing covers. Null means all providers (Super Admin only).
     *
     * @param  list<string>  $roles
     */
    protected function listingProviderId(mixed $requested, array $roles): ?int
    {
        $actor = $this->actor();
        if ($actor->isFitTrackAdminUser() && $actor->isSuperAdmin()) {
            return $requested ? (int) $requested : null;
        }

        $providerId = $requested ? (int) $requested : $actor->service_provider_id;
        $this->authorizeProvider($providerId, $roles);

        return $providerId;
    }
}
