<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramDetails;
use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProviderPermissionTest extends TestCase
{
    use RefreshDatabase;

    private ServiceProvider $gym;

    private ServiceProvider $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => base64_encode(random_bytes(32))]);
        Role::syncRoleDefinitions();
        $this->gym = ServiceProvider::create(['name' => 'Gym', 'code' => 'GYM-1', 'is_diet_enabled' => true]);
        $this->other = ServiceProvider::create(['name' => 'Other', 'code' => 'GYM-2']);
    }

    private function makeUser(string $type, ?ServiceProvider $provider, string ...$roles): User
    {
        static $n = 0;
        $n++;
        $user = User::create([
            'name' => "User $n",
            'username' => "user$n",
            'email' => "user$n@gym.test",
            'password' => 'password',
            'user_type' => $type,
            'service_provider_id' => $provider?->id,
        ]);
        $user->roles()->sync(Role::whereIn('role_name', $roles)->pluck('id'));

        return $user;
    }

    private function actingWithJwt(User $user): self
    {
        auth('api')->forgetUser();
        $token = auth('api')->login($user);
        auth('api')->unsetToken();
        auth('api')->forgetUser();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_users_without_roles_cannot_manage_anything(): void
    {
        $nobody = $this->makeUser('staff', $this->gym);
        $member = $this->makeUser('member', $this->gym);

        $this->actingWithJwt($nobody)->getJson('/api/staff')->assertForbidden();
        $this->actingWithJwt($nobody)->getJson('/api/members')->assertForbidden();
        $this->actingWithJwt($nobody)->deleteJson("/api/members/{$member->id}")->assertForbidden();
        $this->actingWithJwt($nobody)->getJson('/api/role-templates')->assertForbidden();
        $this->actingWithJwt($nobody)->putJson("/api/provider-config/{$this->gym->id}", ['name' => 'X'])->assertForbidden();
        $this->actingWithJwt($member)->getJson('/api/staff')->assertForbidden();
    }

    public function test_provider_admin_is_limited_to_own_provider(): void
    {
        $admin = $this->makeUser('staff', $this->gym, Role::ROLE_PROVIDER_ADMIN);
        $mine = $this->makeUser('staff', $this->gym);
        $theirs = $this->makeUser('staff', $this->other);

        $this->actingWithJwt($admin)->getJson('/api/staff')->assertOk()->assertJsonCount(2, 'data');
        $this->actingWithJwt($admin)->getJson("/api/staff?service_provider_id={$this->other->id}")->assertForbidden();
        $this->actingWithJwt($admin)->postJson("/api/staff/{$mine->id}/lock")->assertOk();
        $this->actingWithJwt($admin)->postJson("/api/staff/{$theirs->id}/lock")->assertForbidden();
        $this->actingWithJwt($admin)->postJson("/api/staff/{$theirs->id}/reset-password", ['password' => 'secret123'])->assertForbidden();
        $this->actingWithJwt($admin)->postJson("/api/staff/{$admin->id}/lock")->assertStatus(422);
    }

    public function test_create_staff_alone_cannot_grant_roles(): void
    {
        $creator = $this->makeUser('staff', $this->gym, Role::ROLE_CREATE_STAFF);
        $body = [
            'name' => 'New', 'username' => 'newstaff', 'email' => 'new@gym.test',
            'password' => 'secret123', 'service_provider_id' => $this->gym->id,
        ];

        $this->actingWithJwt($creator)->postJson('/api/staff', $body + ['roles' => [Role::ROLE_PROVIDER_ADMIN]])->assertForbidden();
        $this->actingWithJwt($creator)->postJson('/api/staff', $body)->assertCreated();
        $this->actingWithJwt($creator)->putJson("/api/staff/{$creator->id}", ['roles' => [Role::ROLE_PROVIDER_ADMIN]])->assertForbidden();
    }

    public function test_member_admin_flow_and_trainer_assignment(): void
    {
        $admin = $this->makeUser('staff', $this->gym, Role::ROLE_MEMBER_ADMIN);
        $trainer = $this->makeUser('staff', $this->gym, Role::ROLE_TRAINER);
        $foreignTrainer = $this->makeUser('staff', $this->other, Role::ROLE_TRAINER);
        $loose = $this->makeUser('member', null);
        $taken = $this->makeUser('member', $this->other);

        $add = fn (string $id) => $this->actingWithJwt($admin)->postJson('/api/members/add-to-provider', [
            'identifier' => $id, 'service_provider_id' => $this->gym->id,
        ]);
        $add($loose->username)->assertOk();
        $add($taken->email)->assertStatus(422);

        $assign = fn (User $t) => $this->actingWithJwt($admin)->postJson('/api/members/assign-trainer', [
            'member_id' => $loose->id, 'trainer_id' => $t->id,
        ]);
        $assign($foreignTrainer)->assertStatus(422);
        $assign($trainer)->assertOk();
        $this->assertSame([$trainer->id], $loose->trainers()->pluck('users.id')->all());

        $this->actingWithJwt($admin)->postJson('/api/members/remove-from-provider', ['user_id' => $loose->id])->assertOk();
        $this->assertSame(0, $loose->trainers()->count());
        $this->actingWithJwt($admin)->postJson('/api/members/remove-from-provider', ['user_id' => $taken->id])->assertForbidden();
    }

    public function test_member_roles_are_inherited_from_provider_services(): void
    {
        $member = $this->makeUser('member', $this->gym);

        $this->actingWithJwt($member)->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('data.roles', [Role::MEMBER_WORKOUT_SUBMIT, Role::MEMBER_DIET_SUBMIT]);
    }

    public function test_programs_are_scoped_and_members_submit_only_progress(): void
    {
        $coach = $this->makeUser('staff', $this->gym, Role::ROLE_PROGRAM, Role::ROLE_TRAINER);
        $outsider = $this->makeUser('staff', $this->other, Role::ROLE_PROGRAM, Role::ROLE_TRAINER);
        $member = $this->makeUser('member', $this->gym);

        $programId = $this->actingWithJwt($coach)->postJson('/api/program', ['name' => 'Base'])->assertCreated()->json('data.id');

        $this->actingWithJwt($outsider)->getJson("/api/program?id={$programId}")->assertForbidden();
        $this->actingWithJwt($outsider)->postJson('/api/program/update', ['id' => $programId, 'name' => 'Mine'])->assertForbidden();
        $this->actingWithJwt($outsider)->deleteJson('/api/program', ['id' => $programId])->assertForbidden();
        $this->actingWithJwt($member)->postJson('/api/program', ['name' => 'Nope'])->assertForbidden();

        $this->actingWithJwt($coach)->postJson('/api/trainer/assign-program', [
            'member_id' => $member->id, 'program_id' => $programId,
        ])->assertOk();
        $enrollment = ProgramDetails::firstOrFail();

        $this->actingWithJwt($member)->getJson('/api/programs')->assertOk()->assertJsonCount(1, 'data');
        $this->actingWithJwt($member)->postJson('/api/program-details/update', [
            'id' => $enrollment->id, 'completion_status' => 40,
        ])->assertOk();
        $this->actingWithJwt($member)->postJson('/api/program-details/update', [
            'id' => $enrollment->id, 'weeks' => 2,
        ])->assertForbidden();
        $this->actingWithJwt($outsider)->postJson('/api/program-details/update', [
            'id' => $enrollment->id, 'completion_status' => 1,
        ])->assertForbidden();
        $this->assertSame(1, Program::count());
    }

    public function test_public_registration_only_creates_unaffiliated_members(): void
    {
        $body = ['name' => 'A', 'username' => 'selfreg', 'email' => 'self@gym.test', 'password' => 'secret123'];

        $this->postJson('/api/auth/register', $body + ['role' => Role::ROLE_PROVIDER_ADMIN])->assertStatus(422);
        $this->postJson('/api/auth/register', $body + ['service_provider_id' => $this->gym->id])->assertStatus(422);
        $this->postJson('/api/auth/register', $body)->assertCreated()->assertJsonPath('data.user.user_type', 'member');
    }
}
