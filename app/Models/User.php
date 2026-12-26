<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

#[Fillable(['name', 'username', 'email', 'password', 'user_type', 'service_provider_id', 'is_locked', 'created_by'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->service_provider_id === null) {
                return;
            }

            $provider = ServiceProvider::query()->find($user->service_provider_id);
            if (! $provider) {
                return;
            }

            if ($provider->isFitTrackAdmin() && $user->user_type !== 'fittrack_user') {
                throw new DomainException('Only FitTrack Users are allowed in the FitTrack Admin Provider.');
            }

            if (! $provider->isFitTrackAdmin() && $user->user_type === 'fittrack_user') {
                throw new DomainException('FitTrack users can only belong to the FitTrack Admin Provider (FTRACK-FTK).');
            }
        });
    }

    /**
     * Get the identifier stored in the JWT subject claim.
     */
    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /**
     * Add custom claims to a JWT.
     *
     * @return array<string, mixed>
     */
    public function getJWTCustomClaims(): array
    {
        return [];
    }

    public function serviceProvider(): BelongsTo
    {
        return $this->belongsTo(ServiceProvider::class, 'service_provider_id');
    }

    public function details(): HasOne
    {
        return $this->hasOne(ProgramDetails::class);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    public function hasRole(string $roleName): bool
    {
        if ($this->relationLoaded('roles')) {
            return $this->getRelation('roles')->contains('role_name', $roleName);
        }

        return $this->roles()->where('role_name', $roleName)->exists();
    }

    /**
     * @param  list<string>  $roleNames
     */
    public function hasAnyRole(array $roleNames): bool
    {
        if ($this->relationLoaded('roles')) {
            return $this->getRelation('roles')->pluck('role_name')->intersect($roleNames)->isNotEmpty();
        }

        return $this->roles()->whereIn('role_name', $roleNames)->exists();
    }

    /**
     * @return list<string>
     */
    public function roleNames(): array
    {
        if ($this->user_type === 'member') {
            return $this->inheritedMemberRoles();
        }

        if ($this->relationLoaded('roles')) {
            return $this->getRelation('roles')->pluck('role_name')->values()->all();
        }

        return $this->roles()->pluck('role_name')->values()->all();
    }

    /**
     * @return list<string>
     */
    private function inheritedMemberRoles(): array
    {
        $provider = $this->serviceProvider;
        if (! $provider) {
            return [];
        }

        return array_values(array_filter([
            Role::MEMBER_WORKOUT_SUBMIT,
            $provider->is_diet_enabled ? Role::MEMBER_DIET_SUBMIT : null,
            $provider->is_billing_enabled ? Role::MEMBER_BILLING_SUBMIT : null,
        ]));
    }

    /**
     * A FitTrack Super Admin may act on any provider; staff only on their own, with one of the roles.
     *
     * @param  list<string>  $roleNames
     */
    public function canActOnProvider(?int $providerId, array $roleNames): bool
    {
        if ($this->isFitTrackAdminUser()) {
            return $this->isSuperAdmin();
        }

        return $this->user_type === 'staff'
            && $providerId !== null
            && (int) $this->service_provider_id === $providerId
            && $this->hasAnyRole($roleNames);
    }

    public function trainers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'member_trainers', 'member_id', 'trainer_id')
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    /**
     * The user shape returned by every auth and user management endpoint.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'user_type' => $this->user_type,
            'service_provider_id' => $this->service_provider_id,
            'service_provider' => $this->serviceProvider?->only(['id', 'name', 'code', 'is_diet_enabled', 'is_billing_enabled']),
            'is_locked' => (bool) $this->is_locked,
            'roles' => $this->roleNames(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }

    public function isFitTrackUser(): bool
    {
        return $this->user_type === 'fittrack_user';
    }

    public function belongsToFitTrackAdmin(): bool
    {
        if ($this->service_provider_id === null) {
            return false;
        }

        if ($this->relationLoaded('serviceProvider')) {
            return $this->getRelation('serviceProvider')?->isFitTrackAdmin() ?? false;
        }

        return ServiceProvider::query()
            ->whereKey($this->service_provider_id)
            ->where('type', ServiceProvider::TYPE_FITTRACK_ADMIN)
            ->exists();
    }

    public function isFitTrackAdminUser(): bool
    {
        return $this->isFitTrackUser() && $this->belongsToFitTrackAdmin();
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(Role::ROLE_SUPER_ADMIN);
    }
}
