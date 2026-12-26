<?php

namespace App\Console\Commands;

use App\Models\Program;
use App\Models\ProgramDetails;
use App\Models\Role;
use App\Models\RoleTemplate;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SeedDummyData extends Command
{
    protected $signature = 'fittrack:seed-dummy-data';

    protected $description = 'Seed dummy data for a regular service provider and its users.';

    public function handle(): int
    {
        $roleMap = Role::query()
            ->whereIn('role_name', [Role::ROLE_TRAINER, Role::ROLE_PROGRAM])
            ->pluck('id', 'role_name');

        if (! $roleMap->has(Role::ROLE_TRAINER) || ! $roleMap->has(Role::ROLE_PROGRAM)) {
            $this->error('Required roles are missing from the roles table. Run php artisan fittrack:create-superadmin first.');

            return self::FAILURE;
        }

        $this->info('Seeding regular service provider...');
        $provider = ServiceProvider::firstOrCreate(
            ['code' => 'FT-DHK'],
            [
                'name' => 'FitTrack Demo Gym',
                'type' => ServiceProvider::TYPE_REGULAR,
                'location' => 'Dhaka, Bangladesh',
                'description' => 'Demo regular service provider for testing.',
                'is_diet_enabled' => true,
                'is_billing_enabled' => true,
            ]
        );

        $this->info('Seeding regular service users...');
        $staffUser = User::firstOrCreate(
            ['username' => 'staffuser'],
            [
                'name' => 'Staff User',
                'email' => 'staff@fittrack.test',
                'password' => 'password',
                'user_type' => 'staff',
                'service_provider_id' => $provider->id,
                'is_locked' => false,
            ]
        );
        $staffUser->roles()->syncWithoutDetaching([
            $roleMap->get(Role::ROLE_TRAINER),
            $roleMap->get(Role::ROLE_PROGRAM),
        ]);

        $member = User::firstOrCreate(
            ['username' => 'member1'],
            [
                'name' => 'Demo Member',
                'email' => 'member@fittrack.test',
                'password' => 'password',
                'user_type' => 'member',
                'service_provider_id' => $provider->id,
                'is_locked' => false,
            ]
        );

        $this->info('Seeding program...');
        $program = Program::firstOrCreate(
            [
                'name' => 'Full Body Functional Hypertrophy',
                'created_by' => $staffUser->id,
            ],
            [
                'admin' => $staffUser->id,
                'service_provider_id' => $provider->id,
                'enrollment_code' => Str::upper(Str::random(8)),
                'description' => '3-day per week functional hypertrophy workout program.',
            ]
        );

        $this->info('Seeding program details...');
        ProgramDetails::firstOrCreate(
            [
                'user_id' => $member->id,
                'program_id' => $program->id,
            ],
            [
                'start_date' => now()->format('Y-m-d'),
                'weeks' => 10,
                'program_timeline' => "Phase 1: Strength (Weeks 1-4)\nPhase 2: Power (Weeks 5-10)",
                'user_timeline' => 'Registered and completed mobility assessment.',
                'completion_status' => 0,
            ]
        );

        $this->info('Seeding role template...');
        RoleTemplate::firstOrCreate(
            [
                'service_provider_id' => $provider->id,
                'name' => 'Trainer Template',
            ],
            [
                'roles' => [Role::ROLE_TRAINER, Role::ROLE_PROGRAM],
                'created_by' => $staffUser->id,
            ]
        );

        $this->info('Dummy data for regular service provider seeded successfully.');

        return self::SUCCESS;
    }
}
