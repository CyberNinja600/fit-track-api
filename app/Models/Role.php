<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

#[Fillable(['role_name', 'description'])]
class Role extends Model
{
    public const ROLE_SUPER_ADMIN = 'Super Admin';

    public const ROLE_USER = 'User';

    public const ROLE_SERVICE_PROVIDER_ADMIN = 'Service Provider Admin';

    public const ROLE_MASTER_LOGIN = 'Master Login';

    public const ROLE_PROVIDER_ADMIN = 'Provider Admin';

    public const ROLE_PROVIDER_CONFIG = 'Provider Config';

    public const ROLE_MEMBER_ADMIN = 'Member Admin';

    public const ROLE_TRAINER = 'Trainer';

    public const ROLE_PROGRAM = 'Program';

    public const ROLE_RESET_USER_PASSWORD = 'Reset User Password';

    public const ROLE_LOCK_UNLOCK_USER = 'Lock Unlock User';

    public const ROLE_ROLE_TEMPLATE = 'Role Template';

    public const ROLE_ASSIGN_USER_ROLE = 'Assign User Role';

    public const ROLE_CREATE_STAFF = 'Create Staff';

    public const ROLE_CREATE_MEMBER = 'Create Member';

    public const ROLE_ADD_MEMBER = 'Add Member';

    public const ROLE_REMOVE_MEMBER = 'Remove Member';

    public const ROLE_ASSIGN_TRAINER = 'Assign Trainer';

    public const ROLE_ASSIGN_PROGRAM = 'Assign Program';

    public const ROLE_ASSIGN_SUB_TRAINER = 'Assign Sub Trainer';

    /** Inherited by members from the provider's enabled services; never stored or assigned. */
    public const MEMBER_WORKOUT_SUBMIT = 'Workout Progress Submit';

    public const MEMBER_DIET_SUBMIT = 'Diet Progress Submit';

    public const MEMBER_BILLING_SUBMIT = 'Billing Submit';

    public const FITTRACK_ROLES = [
        self::ROLE_SUPER_ADMIN => 'Supersedes all actions by non-admin users; can create FitTrack users, assign any role including Super Admin, lock or unlock users, and manage service providers. Non-admin users cannot change Super Admin details or password.',
        self::ROLE_USER => 'Can create FitTrack Admin Provider users and assign non-Super Admin roles within the FitTrack Admin Provider.',
        self::ROLE_SERVICE_PROVIDER_ADMIN => 'Can read regular service providers, create new regular service providers, and enable or disable billing and diet services.',
        self::ROLE_MASTER_LOGIN => 'Can log in to any unlocked non-Super Admin user account by providing the service provider code and username.',
    ];

    public const REGULAR_ROLES = [
        self::ROLE_PROVIDER_ADMIN => 'Can administer staff accounts, role assignments, role templates, password resets, and lock status within a regular service provider.',
        self::ROLE_PROVIDER_CONFIG => 'Can update a regular service provider name, location, and description.',
        self::ROLE_MEMBER_ADMIN => 'Can create members, add existing members to a provider, remove members from a provider, and assign trainers.',
        self::ROLE_TRAINER => 'Can assign training programs and sub-trainers to members.',
        self::ROLE_PROGRAM => 'Can create, read, edit, and delete training programs.',
        self::ROLE_RESET_USER_PASSWORD => 'Can reset passwords for staff users within a regular service provider.',
        self::ROLE_LOCK_UNLOCK_USER => 'Can lock or unlock staff user accounts within a regular service provider.',
        self::ROLE_ROLE_TEMPLATE => 'Can create, edit, and delete reusable role templates for regular service providers.',
        self::ROLE_ASSIGN_USER_ROLE => 'Can assign roles to staff users within a regular service provider.',
        self::ROLE_CREATE_STAFF => 'Can create new staff user accounts for a regular service provider.',
        self::ROLE_CREATE_MEMBER => 'Can create member accounts.',
        self::ROLE_ADD_MEMBER => 'Can add existing members to the provider.',
        self::ROLE_REMOVE_MEMBER => 'Can remove members from the provider.',
        self::ROLE_ASSIGN_TRAINER => 'Can assign a trainer to a member.',
        self::ROLE_ASSIGN_PROGRAM => 'Can assign a program to a member.',
        self::ROLE_ASSIGN_SUB_TRAINER => 'Can assign a sub-trainer to a member.',
    ];

    public const LEGACY_ROLE_MAP = [
        'super_admin' => self::ROLE_SUPER_ADMIN,
        'user' => self::ROLE_USER,
        'service_provider_admin' => self::ROLE_SERVICE_PROVIDER_ADMIN,
        'master_login' => self::ROLE_MASTER_LOGIN,
        'provider_admin' => self::ROLE_PROVIDER_ADMIN,
        'provider_config' => self::ROLE_PROVIDER_CONFIG,
        'member_admin' => self::ROLE_MEMBER_ADMIN,
        'trainer' => self::ROLE_TRAINER,
        'program' => self::ROLE_PROGRAM,
        'reset_user_password' => self::ROLE_RESET_USER_PASSWORD,
        'lock_unlock_user' => self::ROLE_LOCK_UNLOCK_USER,
        'role_template' => self::ROLE_ROLE_TEMPLATE,
        'assign_user_role' => self::ROLE_ASSIGN_USER_ROLE,
        'create_staff' => self::ROLE_CREATE_STAFF,
    ];

    /**
     * @return array<string, string>
     */
    public static function allRoleDefinitions(): array
    {
        return array_merge(self::FITTRACK_ROLES, self::REGULAR_ROLES);
    }

    /**
     * @return list<string>
     */
    public static function fitTrackRoleNames(): array
    {
        return array_keys(self::FITTRACK_ROLES);
    }

    /**
     * @return list<string>
     */
    public static function regularRoleNames(): array
    {
        return array_keys(self::REGULAR_ROLES);
    }

    public static function isFitTrackRole(string $roleName): bool
    {
        return array_key_exists($roleName, self::FITTRACK_ROLES);
    }

    /**
     * Normalize legacy underscore role names, update descriptions, and ensure all canonical roles exist.
     */
    public static function syncRoleDefinitions(): Collection
    {
        $definitions = self::allRoleDefinitions();

        DB::transaction(function () use ($definitions): void {
            foreach (self::LEGACY_ROLE_MAP as $legacyName => $canonicalName) {
                $legacy = static::query()->where('role_name', $legacyName)->first();
                if (! $legacy) {
                    continue;
                }

                $canonical = static::query()->where('role_name', $canonicalName)->first();
                if ($canonical) {
                    $existingUserIds = DB::table('role_user')
                        ->where('role_id', $canonical->id)
                        ->pluck('user_id')
                        ->all();

                    if (! empty($existingUserIds)) {
                        DB::table('role_user')
                            ->where('role_id', $legacy->id)
                            ->whereIn('user_id', $existingUserIds)
                            ->delete();
                    }

                    DB::table('role_user')
                        ->where('role_id', $legacy->id)
                        ->update(['role_id' => $canonical->id]);

                    $legacy->delete();
                } else {
                    $legacy->update([
                        'role_name' => $canonicalName,
                        'description' => $definitions[$canonicalName],
                    ]);
                }
            }

            foreach ($definitions as $roleName => $description) {
                static::query()->updateOrCreate(
                    ['role_name' => $roleName],
                    ['description' => $description]
                );
            }

            RoleTemplate::query()->get()->each(function (RoleTemplate $template): void {
                $roles = is_array($template->roles) ? $template->roles : [];
                $mapped = array_values(array_unique(array_map(
                    fn (string $roleName): string => self::LEGACY_ROLE_MAP[$roleName] ?? $roleName,
                    $roles
                )));
                if ($mapped !== $roles) {
                    $template->update(['roles' => $mapped]);
                }
            });
        });

        return static::query()
            ->whereIn('role_name', array_keys($definitions))
            ->get()
            ->keyBy('role_name');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user');
    }
}
