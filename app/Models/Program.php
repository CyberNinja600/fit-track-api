<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['name', 'service_provider_id', 'created_by', 'admin', 'enrollment_code', 'description'])]
class Program extends Model
{
    protected static function booted(): void
    {
        static::creating(function (Program $program): void {
            if (! $program->created_by) {
                return;
            }

            $creator = User::query()->find($program->created_by);
            if ($creator && ($creator->belongsToFitTrackAdmin() || $creator->isFitTrackUser())) {
                throw new DomainException('Programs cannot be created under the FitTrack Admin Provider.');
            }
        });
    }

    protected function name(): Attribute
    {
        return Attribute::make(
            set: static fn (string $value): string => preg_replace('/\s*[\r\n]+\s*/', ' ', $value),
        );
    }

    public function details(): HasOne
    {
        return $this->hasOne(ProgramDetails::class);
    }
}
