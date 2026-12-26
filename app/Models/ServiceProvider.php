<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'code', 'type', 'location', 'description', 'is_diet_enabled', 'is_billing_enabled'])]
class ServiceProvider extends Model
{
    public const TYPE_FITTRACK_ADMIN = 'fittrack_admin';

    public const TYPE_REGULAR = 'regular';

    public const FITTRACK_ADMIN_CODE = 'FTRACK-FTK';

    public const FITTRACK_ADMIN_NAME = 'FitTrack';

    protected function casts(): array
    {
        return [
            'is_diet_enabled' => 'boolean',
            'is_billing_enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ServiceProvider $provider): void {
            if ($provider->type === null || $provider->type === '') {
                $provider->type = self::TYPE_REGULAR;
            }

            if (! in_array($provider->type, [self::TYPE_FITTRACK_ADMIN, self::TYPE_REGULAR], true)) {
                throw new DomainException('Invalid service provider type.');
            }

            $isAdminType = $provider->type === self::TYPE_FITTRACK_ADMIN;
            $isAdminCode = strtoupper((string) $provider->code) === self::FITTRACK_ADMIN_CODE;

            if ($provider->exists && $provider->getOriginal('type') === self::TYPE_FITTRACK_ADMIN) {
                if (
                    $provider->type !== self::TYPE_FITTRACK_ADMIN
                    || $provider->code !== self::FITTRACK_ADMIN_CODE
                    || $provider->name !== self::FITTRACK_ADMIN_NAME
                ) {
                    throw new DomainException('The FitTrack Admin Provider type, name, and code cannot be changed.');
                }
            }

            if ($isAdminType) {
                if ($provider->code !== self::FITTRACK_ADMIN_CODE || $provider->name !== self::FITTRACK_ADMIN_NAME) {
                    throw new DomainException('The FitTrack Admin Provider must use name "FitTrack" and code "FTRACK-FTK".');
                }

                if ($provider->is_diet_enabled || $provider->is_billing_enabled) {
                    throw new DomainException('Services (diet, billing) cannot be enabled on the FitTrack Admin Provider.');
                }

                $otherAdminExists = static::query()
                    ->where('type', self::TYPE_FITTRACK_ADMIN)
                    ->when($provider->exists, fn ($query) => $query->whereKeyNot($provider->getKey()))
                    ->exists();

                if ($otherAdminExists) {
                    throw new DomainException('Only one FitTrack Admin Provider (FitTrack / FTRACK-FTK) is allowed.');
                }
            } elseif ($isAdminCode) {
                throw new DomainException('Provider code FTRACK-FTK is reserved for the FitTrack Admin Provider.');
            }
        });

        static::deleting(function (ServiceProvider $provider): void {
            if ($provider->isFitTrackAdmin()) {
                throw new DomainException('The FitTrack Admin Provider cannot be deleted.');
            }
        });
    }

    public function isFitTrackAdmin(): bool
    {
        return $this->type === self::TYPE_FITTRACK_ADMIN;
    }

    public function isRegular(): bool
    {
        return $this->type === self::TYPE_REGULAR;
    }

    public static function fitTrackAdmin(): ?self
    {
        return static::query()->where('type', self::TYPE_FITTRACK_ADMIN)->first();
    }

    public static function ensureFitTrackAdmin(): self
    {
        $existingAdmin = static::fitTrackAdmin();
        if ($existingAdmin) {
            return $existingAdmin;
        }

        $byCode = static::query()->where('code', self::FITTRACK_ADMIN_CODE)->first();
        if ($byCode) {
            $byCode->forceFill([
                'name' => self::FITTRACK_ADMIN_NAME,
                'type' => self::TYPE_FITTRACK_ADMIN,
                'is_diet_enabled' => false,
                'is_billing_enabled' => false,
            ])->save();

            return $byCode;
        }

        return static::query()->create([
            'name' => self::FITTRACK_ADMIN_NAME,
            'code' => self::FITTRACK_ADMIN_CODE,
            'type' => self::TYPE_FITTRACK_ADMIN,
            'location' => 'System',
            'description' => 'FitTrack Admin Provider',
            'is_diet_enabled' => false,
            'is_billing_enabled' => false,
        ]);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'service_provider_id');
    }
}
