<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\User;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreateSuperAdmin extends Command
{
    protected $signature = 'fittrack:create-superadmin
        {--name=Khan Abrar Shams : Name of the user}
        {--username=abrar : Username}
        {--email=khan.abrarshams@gmail.com : Email}
        {--password=password : Password}
        {--if-missing : Succeed without changes when this Super Admin already exists (for deploy scripts)}';

    protected $description = 'Fill/normalize the roles table and create a FitTrack Super Admin user under FitTrack (FTRACK-FTK)';

    public function handle(): int
    {
        $roles = Role::syncRoleDefinitions();
        $this->info("Roles table synced ({$roles->count()} roles).");

        $email = $this->option('email');
        $username = $this->option('username');

        $existing = User::where('email', $email)->where('username', $username)->first();
        if ($this->option('if-missing') && $existing?->isFitTrackAdminUser() && $existing->isSuperAdmin()) {
            $this->info("Super Admin already exists: {$existing->email}. Account left unchanged.");

            return self::SUCCESS;
        }

        if (User::where('email', $email)->exists()) {
            $this->error("A user with email {$email} already exists.");

            return self::FAILURE;
        }

        if (User::where('username', $username)->exists()) {
            $this->error("A user with username {$username} already exists.");

            return self::FAILURE;
        }

        try {
            $provider = ServiceProvider::ensureFitTrackAdmin();
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $user = User::create([
            'name' => $this->option('name'),
            'username' => $username,
            'email' => $email,
            'password' => Hash::make($this->option('password')),
            'user_type' => 'fittrack_user',
            'service_provider_id' => $provider->id,
            'is_locked' => false,
        ]);

        $user->roles()->syncWithoutDetaching([$roles->get(Role::ROLE_SUPER_ADMIN)->id]);

        $this->info("Super Admin created: {$user->email} (id {$user->id}) under provider {$provider->name} ({$provider->code})");

        return self::SUCCESS;
    }
}
