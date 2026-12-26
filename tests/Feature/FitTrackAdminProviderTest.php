<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\Role;
use App\Models\RoleTemplate;
use App\Models\ServiceProvider;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FitTrackAdminProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! config('jwt.secret')) {
            config(['jwt.secret' => base64_encode(random_bytes(32))]);
        }
    }

    private function createSuperAdminUser(string $username = 'abrar', string $email = 'khan.abrarshams@gmail.com'): User
    {
        $provider = ServiceProvider::ensureFitTrackAdmin();
        $roles = Role::syncRoleDefinitions();

        $user = User::create([
            'name' => 'Super Admin',
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('password'),
            'user_type' => 'fittrack_user',
            'service_provider_id' => $provider->id,
            'is_locked' => false,
        ]);
        $user->roles()->sync([$roles->get(Role::ROLE_SUPER_ADMIN)->id]);

        return $user;
    }

    private function createFitTrackUser(array $roleNames, string $username, string $email): User
    {
        $provider = ServiceProvider::ensureFitTrackAdmin();
        $roles = Role::syncRoleDefinitions();

        $user = User::create([
            'name' => ucfirst($username),
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('password'),
            'user_type' => 'fittrack_user',
            'service_provider_id' => $provider->id,
            'is_locked' => false,
        ]);

        $ids = collect($roleNames)->map(fn (string $name) => $roles->get($name)->id)->all();
        $user->roles()->sync($ids);

        return $user;
    }

    private function createRegularProvider(string $code = 'ABC-LOC', string $name = 'ABC Gym'): ServiceProvider
    {
        return ServiceProvider::create([
            'name' => $name,
            'code' => $code,
            'type' => ServiceProvider::TYPE_REGULAR,
            'location' => 'Dhaka',
            'description' => 'Regular gym',
            'is_diet_enabled' => false,
            'is_billing_enabled' => false,
        ]);
    }

    private function actingWithJwt(User $user): self
    {
        $guard = auth('api');
        $guard->forgetUser();
        $token = $guard->login($user);
        $guard->unsetToken();
        $guard->forgetUser();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_create_superadmin_command_creates_fittrack_provider_and_super_admin(): void
    {
        $this->artisan('fittrack:create-superadmin')
            ->assertSuccessful();

        $provider = ServiceProvider::where('code', 'FTRACK-FTK')->first();
        $this->assertNotNull($provider);
        $this->assertSame('FitTrack', $provider->name);
        $this->assertSame(ServiceProvider::TYPE_FITTRACK_ADMIN, $provider->type);
        $this->assertFalse($provider->is_diet_enabled);
        $this->assertFalse($provider->is_billing_enabled);

        $superAdmin = User::where('email', 'khan.abrarshams@gmail.com')->first();
        $this->assertNotNull($superAdmin);
        $this->assertSame('fittrack_user', $superAdmin->user_type);
        $this->assertSame($provider->id, $superAdmin->service_provider_id);
        $this->assertTrue($superAdmin->hasRole(Role::ROLE_SUPER_ADMIN));

        foreach (Role::allRoleDefinitions() as $roleName => $description) {
            $this->assertStringNotContainsString('_', $roleName);
            $this->assertNotEmpty($description);
            $this->assertDatabaseHas('roles', [
                'role_name' => $roleName,
                'description' => $description,
            ]);
        }

        // With --if-missing, running it again succeeds without changing the account
        $this->artisan('fittrack:create-superadmin', ['--password' => 'different-password', '--if-missing' => true])
            ->assertSuccessful();
        $this->assertSame($superAdmin->password, $superAdmin->fresh()->password);
        $this->assertSame(1, User::count());

        // Duplicate email fails
        $this->artisan('fittrack:create-superadmin', ['--username' => 'other'])
            ->assertFailed();

        // Duplicate username fails
        $this->artisan('fittrack:create-superadmin', ['--email' => 'other@example.com'])
            ->assertFailed();
    }

    public function test_create_superadmin_normalizes_legacy_underscore_roles(): void
    {
        $provider = ServiceProvider::ensureFitTrackAdmin();
        $legacySuper = Role::create(['role_name' => 'super_admin', 'description' => 'Old desc']);
        $legacySp = Role::create(['role_name' => 'service_provider_admin', 'description' => 'Old SP desc']);
        $legacyTrainer = Role::create(['role_name' => 'trainer', 'description' => 'Old trainer']);

        $existingUser = User::create([
            'name' => 'Existing Admin',
            'username' => 'existingadmin',
            'email' => 'existing@fittrack.test',
            'password' => Hash::make('password'),
            'user_type' => 'fittrack_user',
            'service_provider_id' => $provider->id,
            'is_locked' => false,
        ]);
        $existingUser->roles()->attach([$legacySuper->id, $legacySp->id]);

        $regular = $this->createRegularProvider();
        $template = RoleTemplate::create([
            'service_provider_id' => $regular->id,
            'name' => 'Legacy Template',
            'roles' => ['trainer', 'program'],
            'created_by' => $existingUser->id,
        ]);

        $this->artisan('fittrack:create-superadmin', [
            '--username' => 'existingadmin',
            '--email' => 'existing@fittrack.test',
        ])->assertFailed();

        $this->assertDatabaseMissing('roles', ['role_name' => 'super_admin']);
        $this->assertDatabaseMissing('roles', ['role_name' => 'service_provider_admin']);
        $this->assertDatabaseMissing('roles', ['role_name' => 'trainer']);
        $this->assertDatabaseHas('roles', ['role_name' => Role::ROLE_SUPER_ADMIN]);
        $this->assertDatabaseHas('roles', ['role_name' => Role::ROLE_SERVICE_PROVIDER_ADMIN]);
        $this->assertDatabaseHas('roles', ['role_name' => Role::ROLE_TRAINER]);
        $this->assertTrue($existingUser->fresh()->hasRole(Role::ROLE_SUPER_ADMIN));
        $this->assertTrue($existingUser->fresh()->hasRole(Role::ROLE_SERVICE_PROVIDER_ADMIN));
        $this->assertSame([Role::ROLE_TRAINER, Role::ROLE_PROGRAM], $template->fresh()->roles);
        $this->assertNotSame('Old trainer', Role::where('role_name', Role::ROLE_TRAINER)->value('description'));
        unset($legacyTrainer);
    }

    public function test_seed_dummy_data_creates_only_regular_provider_data_and_is_idempotent(): void
    {
        // Must not populate roles table by itself
        $this->artisan('fittrack:seed-dummy-data')->assertFailed();
        $this->assertSame(0, Role::count());

        $this->artisan('fittrack:create-superadmin')->assertSuccessful();
        $roleCountBeforeSeed = Role::count();

        $this->artisan('fittrack:seed-dummy-data')->assertSuccessful();
        $this->artisan('fittrack:seed-dummy-data')->assertSuccessful();

        $this->assertSame($roleCountBeforeSeed, Role::count());

        $regularProvider = ServiceProvider::where('code', 'FT-DHK')->first();
        $this->assertNotNull($regularProvider);
        $this->assertSame(ServiceProvider::TYPE_REGULAR, $regularProvider->type);
        $this->assertTrue($regularProvider->is_diet_enabled);
        $this->assertTrue($regularProvider->is_billing_enabled);

        $staff = User::where('username', 'staffuser')->first();
        $this->assertNotNull($staff);
        $this->assertSame('staff', $staff->user_type);
        $this->assertSame($regularProvider->id, $staff->service_provider_id);
        $this->assertTrue($staff->hasRole(Role::ROLE_TRAINER));
        $this->assertTrue($staff->hasRole(Role::ROLE_PROGRAM));
        $this->assertFalse($staff->hasRole(Role::ROLE_SUPER_ADMIN));

        $member = User::where('username', 'member1')->first();
        $this->assertNotNull($member);
        $this->assertSame('member', $member->user_type);
        $this->assertSame($regularProvider->id, $member->service_provider_id);

        $this->assertSame(1, Program::count());
        $this->assertSame(1, RoleTemplate::count());
    }

    public function test_only_one_fittrack_admin_provider_is_allowed_and_protected(): void
    {
        $admin = ServiceProvider::ensureFitTrackAdmin();

        $this->expectException(DomainException::class);
        ServiceProvider::create([
            'name' => 'FitTrack',
            'code' => 'FTRACK-2',
            'type' => ServiceProvider::TYPE_FITTRACK_ADMIN,
        ]);

        // Keep assertions explicit in separate blocks
        unset($admin);
    }

    public function test_fittrack_admin_provider_cannot_be_mutated_deleted_or_duplicated_via_api(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $adminProvider = ServiceProvider::fitTrackAdmin();
        $regular = $this->createRegularProvider();

        // Cannot create a second FitTrack Admin Provider
        $this->actingWithJwt($superAdmin)
            ->postJson('/api/service-providers', [
                'name' => 'FitTrack',
                'code' => 'OTHER-FTK',
                'type' => 'fittrack_admin',
            ])
            ->assertStatus(422);

        // Cannot reserve FTRACK-FTK code
        $this->actingWithJwt($superAdmin)
            ->postJson('/api/service-providers', [
                'name' => 'Fake',
                'code' => 'FTRACK-FTK',
                'type' => 'regular',
            ])
            ->assertStatus(422);

        // Cannot rename, change code, change type, or enable services on FTRACK-FTK
        $this->actingWithJwt($superAdmin)
            ->putJson("/api/service-providers/{$adminProvider->id}", ['name' => 'Renamed'])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->putJson("/api/service-providers/{$adminProvider->id}", ['code' => 'NEW-CODE'])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->putJson("/api/service-providers/{$adminProvider->id}", ['type' => 'regular'])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->putJson("/api/service-providers/{$adminProvider->id}", ['is_diet_enabled' => true])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->putJson("/api/service-providers/{$adminProvider->id}", ['is_billing_enabled' => true])
            ->assertStatus(422);

        // Cannot delete FTRACK-FTK
        $this->actingWithJwt($superAdmin)
            ->deleteJson("/api/service-providers/{$adminProvider->id}")
            ->assertStatus(422);

        // Cannot promote regular provider to fittrack_admin
        $this->actingWithJwt($superAdmin)
            ->putJson("/api/service-providers/{$regular->id}", ['type' => 'fittrack_admin'])
            ->assertStatus(422);

        // Cannot change FTRACK-FTK name via provider-config
        $this->actingWithJwt($superAdmin)
            ->putJson("/api/provider-config/{$adminProvider->id}", ['name' => 'Other'])
            ->assertStatus(422);
    }

    public function test_super_admin_supersedes_user_and_provider_admin_and_manages_locks(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $regular = $this->createRegularProvider();

        // Super admin (without 'user' role) can create user with any FitTrack role including super_admin
        $createRes = $this->actingWithJwt($superAdmin)
            ->postJson('/api/fittrack-users', [
                'name' => 'Second Super',
                'username' => 'super2',
                'email' => 'super2@fittrack.test',
                'password' => 'secret123',
                'roles' => [Role::ROLE_SUPER_ADMIN],
            ])
            ->assertStatus(201);

        $secondId = $createRes->json('data.id');
        $this->assertSame([Role::ROLE_SUPER_ADMIN], $createRes->json('data.roles'));
        $this->assertSame('fittrack_user', $createRes->json('data.user_type'));

        // Cannot lock self
        $this->actingWithJwt($superAdmin)
            ->postJson("/api/fittrack-users/{$superAdmin->id}/lock")
            ->assertStatus(422);

        // Can lock and unlock another user
        $this->actingWithJwt($superAdmin)
            ->postJson("/api/fittrack-users/{$secondId}/lock")
            ->assertStatus(200);

        $this->assertTrue(User::findOrFail($secondId)->is_locked);

        // Locked user cannot login
        auth('api')->unsetToken();
        auth('api')->forgetUser();
        $this->postJson('/api/auth/login', [
            'email' => 'super2@fittrack.test',
            'password' => 'secret123',
            'service_provider_code' => 'FTRACK-FTK',
        ])->assertStatus(403);

        // Unlock and login succeeds
        $this->actingWithJwt($superAdmin)
            ->postJson("/api/fittrack-users/{$secondId}/unlock")
            ->assertStatus(200);

        auth('api')->unsetToken();
        auth('api')->forgetUser();
        $loginRes = $this->postJson('/api/auth/login', [
            'email' => 'super2@fittrack.test',
            'password' => 'secret123',
            'service_provider_code' => 'FTRACK-FTK',
        ])->assertStatus(200);

        // Lock again and verify existing token is rejected on protected route
        $token = $loginRes->json('data.accessToken');
        $this->actingWithJwt($superAdmin)
            ->postJson("/api/fittrack-users/{$secondId}/lock")
            ->assertStatus(200);

        auth('api')->unsetToken();
        auth('api')->forgetUser();
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/user')
            ->assertStatus(403);

        // Super admin supersedes service_provider_admin
        $this->actingWithJwt($superAdmin)
            ->getJson('/api/service-providers')
            ->assertStatus(200);

        $this->actingWithJwt($superAdmin)
            ->putJson("/api/service-providers/{$regular->id}", [
                'is_diet_enabled' => true,
                'is_billing_enabled' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.is_diet_enabled', true)
            ->assertJsonPath('data.is_billing_enabled', true);
    }

    public function test_user_role_restrictions_and_super_admin_protection(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $manager = $this->createFitTrackUser([Role::ROLE_USER], 'usermanager', 'manager@fittrack.test');
        $target = $this->createFitTrackUser([], 'plainuser', 'plain@fittrack.test');

        // Can create FitTrack user with non-super-admin role
        $this->actingWithJwt($manager)
            ->postJson('/api/fittrack-users', [
                'name' => 'SP Admin',
                'username' => 'spadmin1',
                'email' => 'spadmin1@fittrack.test',
                'password' => 'secret123',
                'roles' => [Role::ROLE_SERVICE_PROVIDER_ADMIN],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.roles', [Role::ROLE_SERVICE_PROVIDER_ADMIN]);

        // Cannot create user with Super Admin role
        $this->actingWithJwt($manager)
            ->postJson('/api/fittrack-users', [
                'name' => 'Bad Super',
                'username' => 'badsuper',
                'email' => 'badsuper@fittrack.test',
                'password' => 'secret123',
                'roles' => [Role::ROLE_SUPER_ADMIN],
            ])
            ->assertStatus(403);

        // Cannot assign Super Admin role to existing user
        $this->actingWithJwt($manager)
            ->putJson("/api/fittrack-users/{$target->id}", ['roles' => [Role::ROLE_SUPER_ADMIN]])
            ->assertStatus(403);

        // Can assign non-super-admin FitTrack role and clear it with []
        $this->actingWithJwt($manager)
            ->getJson("/api/fittrack-users/{$target->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.username', 'plainuser')
            ->assertJsonPath('data.roles', []);

        $this->actingWithJwt($manager)
            ->putJson("/api/fittrack-users/{$target->id}", ['roles' => [Role::ROLE_MASTER_LOGIN]])
            ->assertStatus(200)
            ->assertJsonPath('data.roles', [Role::ROLE_MASTER_LOGIN]);

        $this->actingWithJwt($manager)
            ->putJson("/api/fittrack-users/{$target->id}", ['roles' => []])
            ->assertStatus(200)
            ->assertJsonPath('data.roles', []);

        // Cannot modify Super Admin details, password, or roles
        $this->actingWithJwt($manager)
            ->putJson("/api/fittrack-users/{$superAdmin->id}", ['name' => 'Hacked'])
            ->assertStatus(403);

        $this->actingWithJwt($manager)
            ->putJson("/api/fittrack-users/{$superAdmin->id}", ['password' => 'hacked123'])
            ->assertStatus(403);

        $this->actingWithJwt($manager)
            ->putJson("/api/fittrack-users/{$superAdmin->id}", ['roles' => [Role::ROLE_USER]])
            ->assertStatus(403);

        // Cannot lock, unlock, or delete users
        $this->actingWithJwt($manager)
            ->postJson("/api/fittrack-users/{$target->id}/lock")
            ->assertStatus(403);

        $this->actingWithJwt($manager)
            ->putJson("/api/fittrack-users/{$target->id}", ['is_locked' => true])
            ->assertStatus(403);

        $this->actingWithJwt($manager)
            ->deleteJson("/api/fittrack-users/{$target->id}")
            ->assertStatus(403);

        // Cannot access service provider admin endpoints or master login
        $this->actingWithJwt($manager)
            ->getJson('/api/service-providers')
            ->assertStatus(403);

        $this->actingWithJwt($manager)
            ->postJson('/api/master-login', [
                'service_provider_code' => 'FTRACK-FTK',
                'username' => 'plainuser',
            ])
            ->assertStatus(403);
    }

    public function test_role_and_user_type_isolation_between_providers(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $adminProvider = ServiceProvider::fitTrackAdmin();
        $regular = $this->createRegularProvider();
        Role::syncRoleDefinitions();

        // Cannot assign regular roles to fittrack_user
        $this->actingWithJwt($superAdmin)
            ->postJson('/api/fittrack-users', [
                'name' => 'Bad Role',
                'username' => 'badrole',
                'email' => 'badrole@fittrack.test',
                'password' => 'secret123',
                'roles' => [Role::ROLE_TRAINER],
            ])
            ->assertStatus(422);

        // Cannot create fittrack_user in regular provider or staff in FTRACK-FTK
        $this->actingWithJwt($superAdmin)
            ->postJson('/api/fittrack-users', [
                'name' => 'Wrong SP',
                'username' => 'wrongsp',
                'email' => 'wrongsp@fittrack.test',
                'password' => 'secret123',
                'service_provider_id' => $regular->id,
            ])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->postJson('/api/fittrack-users', [
                'name' => 'Wrong Type',
                'username' => 'wrongtype',
                'email' => 'wrongtype@fittrack.test',
                'password' => 'secret123',
                'user_type' => 'staff',
            ])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->postJson('/api/staff', [
                'name' => 'Staff In Admin',
                'username' => 'staffadmin',
                'email' => 'staffadmin@fittrack.test',
                'password' => 'secret123',
                'service_provider_id' => $adminProvider->id,
            ])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->postJson('/api/members', [
                'name' => 'Member In Admin',
                'username' => 'memberadmin',
                'email' => 'memberadmin@fittrack.test',
                'password' => 'secret123',
                'service_provider_id' => $adminProvider->id,
            ])
            ->assertStatus(422);

        // Cannot assign FitTrack roles to regular staff
        foreach (Role::fitTrackRoleNames() as $ftRole) {
            $this->actingWithJwt($superAdmin)
                ->postJson('/api/staff', [
                    'name' => 'Bad Staff',
                    'username' => 'badstaff_'.$ftRole,
                    'email' => "badstaff_{$ftRole}@fittrack.test",
                    'password' => 'secret123',
                    'service_provider_id' => $regular->id,
                    'roles' => [$ftRole],
                ])
                ->assertStatus(422);
        }

        // Valid staff creation and update (regression check for array_except bug)
        $staffRes = $this->actingWithJwt($superAdmin)
            ->postJson('/api/staff', [
                'name' => 'Good Staff',
                'username' => 'goodstaff',
                'email' => 'goodstaff@fittrack.test',
                'password' => 'secret123',
                'service_provider_id' => $regular->id,
                'roles' => [Role::ROLE_TRAINER],
            ])
            ->assertStatus(201);

        $staffId = $staffRes->json('data.id');
        $this->actingWithJwt($superAdmin)
            ->putJson("/api/staff/{$staffId}", ['name' => 'Updated Staff', 'roles' => [Role::ROLE_PROGRAM]])
            ->assertStatus(200);

        $this->actingWithJwt($superAdmin)
            ->putJson("/api/staff/{$staffId}", ['roles' => [Role::ROLE_SUPER_ADMIN]])
            ->assertStatus(422);

        // Cannot create role template for FTRACK-FTK or with FitTrack roles
        $this->actingWithJwt($superAdmin)
            ->postJson('/api/role-templates', [
                'service_provider_id' => $adminProvider->id,
                'name' => 'Bad Template',
                'roles' => [Role::ROLE_TRAINER],
            ])
            ->assertStatus(422);

        $this->actingWithJwt($superAdmin)
            ->postJson('/api/role-templates', [
                'service_provider_id' => $regular->id,
                'name' => 'Bad Template 2',
                'roles' => [Role::ROLE_MASTER_LOGIN],
            ])
            ->assertStatus(422);

        // Public register cannot assign FitTrack roles or fittrack_user
        $this->postJson('/api/auth/register', [
            'name' => 'Attacker',
            'username' => 'attacker',
            'email' => 'attacker@fittrack.test',
            'password' => 'secret123',
            'role' => Role::ROLE_SUPER_ADMIN,
        ])->assertStatus(422);
    }

    public function test_service_provider_admin_can_read_create_and_enable_services_only(): void
    {
        $spAdmin = $this->createFitTrackUser([Role::ROLE_SERVICE_PROVIDER_ADMIN], 'spadmin', 'spadmin@fittrack.test');
        $this->createSuperAdminUser();

        $this->actingWithJwt($spAdmin)
            ->getJson('/api/service-providers')
            ->assertStatus(200);

        $created = $this->actingWithJwt($spAdmin)
            ->postJson('/api/service-providers', [
                'name' => 'Iron Gym',
                'code' => 'IRON-01',
                'location' => 'Dhaka',
                'is_diet_enabled' => false,
                'is_billing_enabled' => false,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.type', ServiceProvider::TYPE_REGULAR);

        $providerId = $created->json('data.id');

        $this->actingWithJwt($spAdmin)
            ->putJson("/api/service-providers/{$providerId}", [
                'is_diet_enabled' => true,
                'is_billing_enabled' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.is_diet_enabled', true)
            ->assertJsonPath('data.is_billing_enabled', true);

        // Cannot delete provider (super_admin only)
        $this->actingWithJwt($spAdmin)
            ->deleteJson("/api/service-providers/{$providerId}")
            ->assertStatus(403);

        // Cannot manage fittrack users
        $this->actingWithJwt($spAdmin)
            ->getJson('/api/fittrack-users')
            ->assertStatus(403);
    }

    public function test_master_login_behavior_and_protections(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $masterUser = $this->createFitTrackUser([Role::ROLE_MASTER_LOGIN], 'master', 'master@fittrack.test');
        $regular = $this->createRegularProvider('GYM-99', 'Gym 99');

        $member = User::create([
            'name' => 'Member One',
            'username' => 'member99',
            'email' => 'member99@gym.test',
            'password' => Hash::make('password'),
            'user_type' => 'member',
            'service_provider_id' => $regular->id,
            'is_locked' => false,
        ]);

        // Master login into regular member succeeds
        $res = $this->actingWithJwt($masterUser)
            ->postJson('/api/master-login', [
                'service_provider_code' => 'GYM-99',
                'username' => 'member99',
            ])
            ->assertStatus(200);

        $this->assertSame((string) $member->id, $res->json('data.user.id'));
        $this->assertNotEmpty($res->json('data.accessToken'));

        // Non-super-admin with master_login cannot impersonate super_admin
        $this->actingWithJwt($masterUser)
            ->postJson('/api/master-login', [
                'service_provider_code' => 'FTRACK-FTK',
                'username' => 'abrar',
            ])
            ->assertStatus(403);

        // Super admin CAN master-login into regular user
        $this->actingWithJwt($superAdmin)
            ->postJson('/api/master-login', [
                'service_provider_code' => 'GYM-99',
                'username' => 'member99',
            ])
            ->assertStatus(200);

        // Locked target user cannot be master-logged into
        $member->update(['is_locked' => true]);
        $this->actingWithJwt($masterUser)
            ->postJson('/api/master-login', [
                'service_provider_code' => 'GYM-99',
                'username' => 'member99',
            ])
            ->assertStatus(403);
    }

    public function test_programs_cannot_be_created_under_fittrack_admin_provider(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $regular = $this->createRegularProvider('GYM-01', 'Gym 01');
        $roles = Role::syncRoleDefinitions();

        $trainer = User::create([
            'name' => 'Trainer One',
            'username' => 'trainer1',
            'email' => 'trainer1@gym.test',
            'password' => Hash::make('password'),
            'user_type' => 'staff',
            'service_provider_id' => $regular->id,
            'is_locked' => false,
        ]);
        $trainer->roles()->sync([$roles->get(Role::ROLE_TRAINER)->id, $roles->get(Role::ROLE_PROGRAM)->id]);

        // Blocked via API for FitTrack super admin
        $this->actingWithJwt($superAdmin)
            ->postJson('/api/program', [
                'name' => 'Forbidden Program',
                'description' => 'Should fail',
            ])
            ->assertStatus(403);

        // Regular trainer CAN create program
        $programRes = $this->actingWithJwt($trainer)
            ->postJson('/api/program', [
                'name' => 'Strength Basics',
                'description' => 'Allowed',
            ])
            ->assertStatus(201);

        $programId = $programRes->json('data.id');

        // Cannot enroll a FitTrack user into a program
        $this->actingWithJwt($trainer)
            ->postJson('/api/program-details', [
                'user_id' => $superAdmin->id,
                'program_id' => $programId,
            ])
            ->assertStatus(422);

        // Blocked even at model layer
        $this->expectException(DomainException::class);
        Program::create([
            'name' => 'Model Blocked',
            'created_by' => $superAdmin->id,
            'admin' => $superAdmin->id,
            'enrollment_code' => 'BLK12345',
        ]);
    }

    public function test_two_step_login_lookup_and_provider_code_authentication(): void
    {
        $superAdmin = $this->createSuperAdminUser('ftkadmin', 'ftkadmin@fittrack.test');
        $regular = $this->createRegularProvider('GYM-55', 'Gym 55');

        $member = User::create([
            'name' => 'Member User',
            'username' => 'member55',
            'email' => 'member55@gym.test',
            'password' => Hash::make('memberpass'),
            'user_type' => 'member',
            'service_provider_id' => $regular->id,
            'is_locked' => false,
        ]);

        $staff = User::create([
            'name' => 'Staff User',
            'username' => 'staff55',
            'email' => 'staff55@gym.test',
            'password' => Hash::make('staffpass'),
            'user_type' => 'staff',
            'service_provider_id' => $regular->id,
            'is_locked' => false,
        ]);

        // Unknown identifier -> 404
        $this->postJson('/api/auth/lookup', ['identifier' => 'nobody@example.com'])
            ->assertStatus(404);

        // Member lookup by email or username -> requires_provider_code: false
        $memberLookup = $this->postJson('/api/auth/lookup', ['identifier' => 'member55@gym.test'])
            ->assertStatus(200)
            ->assertJsonPath('data.user_type', 'member')
            ->assertJsonPath('data.requires_provider_code', false);
        $this->assertArrayNotHasKey('service_provider_code', $memberLookup->json('data'));
        $this->assertArrayNotHasKey('roles', $memberLookup->json('data'));

        $this->postJson('/api/auth/lookup', ['identifier' => 'member55'])
            ->assertStatus(200)
            ->assertJsonPath('data.user_type', 'member')
            ->assertJsonPath('data.requires_provider_code', false);

        // Staff and FitTrack user lookup -> requires_provider_code: true
        $this->postJson('/api/auth/lookup', ['identifier' => 'staff55'])
            ->assertStatus(200)
            ->assertJsonPath('data.user_type', 'staff')
            ->assertJsonPath('data.requires_provider_code', true);

        $this->postJson('/api/auth/lookup', ['identifier' => 'ftkadmin@fittrack.test'])
            ->assertStatus(200)
            ->assertJsonPath('data.user_type', 'fittrack_user')
            ->assertJsonPath('data.requires_provider_code', true);

        // Member can login with email or username and password only
        $this->postJson('/api/auth/login', [
            'identifier' => $member->email,
            'password' => 'memberpass',
        ])->assertStatus(200);

        $this->postJson('/api/auth/login', [
            'identifier' => $member->username,
            'password' => 'memberpass',
        ])->assertStatus(200);

        // Non-member login without provider code -> 422
        $this->postJson('/api/auth/login', [
            'identifier' => $staff->email,
            'password' => 'staffpass',
        ])->assertStatus(422);

        $this->postJson('/api/auth/login', [
            'identifier' => $superAdmin->username,
            'password' => 'password',
        ])->assertStatus(422);

        // Non-member login with wrong provider code -> 401
        $this->postJson('/api/auth/login', [
            'identifier' => $staff->email,
            'password' => 'staffpass',
            'service_provider_code' => 'WRONG-CODE',
        ])->assertStatus(401);

        // Non-member login with wrong password -> 401
        $this->postJson('/api/auth/login', [
            'identifier' => $staff->email,
            'password' => 'wrongpass',
            'service_provider_code' => 'GYM-55',
        ])->assertStatus(401);

        // Non-member login with valid email/username + provider code (case-insensitive) + password -> 200
        $this->postJson('/api/auth/login', [
            'identifier' => $staff->email,
            'password' => 'staffpass',
            'service_provider_code' => 'gym-55',
        ])->assertStatus(200);

        $this->postJson('/api/auth/login', [
            'identifier' => $superAdmin->username,
            'password' => 'password',
            'service_provider_code' => 'FTRACK-FTK',
        ])->assertStatus(200);
    }
}
