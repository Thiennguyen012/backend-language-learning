<?php

namespace Tests\Feature;

use App\Models\Permission\Permission;
use App\Models\Role\Role;
use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Chương 5: RBAC (kiểm tra quyền cấp chức năng) và Object-Level Authorization (chống BOLA/IDOR).
 */
class AuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Một số migration cũ dùng cú pháp MySQL nên chỉ dựng các bảng cần cho kịch bản này.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable()->unique();
            $table->date('birthday')->nullable();
            $table->string('address')->nullable();
            $table->string('avatar')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('remember_token', 100)->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->unsignedTinyInteger('status')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('role_name');
            $table->string('descriptions');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('permission_name');
            $table->string('descriptions');
            $table->timestamps();
        });
        Schema::create('permission_role', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
            $table->timestamps();
        });
        Schema::create('role_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
        });
        Schema::create('speaking_assessments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id');
            $table->foreignId('pronunciation_sentence_id')->nullable();
            $table->uuid('idempotency_key');
            $table->string('request_hash', 64);
            $table->text('reference_text');
            $table->string('dialect', 10);
            $table->string('status', 20)->default('queued');
            $table->string('audio_path');
            $table->timestamp('audio_expires_at')->nullable();
            $table->timestamp('audio_deleted_at')->nullable();
            $table->text('transcript')->nullable();
            $table->json('result')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
        });
        (require database_path('migrations/2026_12_19_000002_add_execution_profile_to_speaking_assessments.php'))->up();

        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        foreach (['speaking_assessments', 'role_user', 'permission_role', 'permissions', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function basicUser(): User
    {
        $role = Role::query()->firstOrCreate(
            ['role_name' => Role::ROLE_BASIC_USER],
            ['descriptions' => 'Basic user']
        );
        $permissionIds = collect(['attempt.do', 'attempt.view', 'attempt.history'])
            ->map(fn (string $name) => Permission::query()->firstOrCreate(
                ['permission_name' => $name],
                ['descriptions' => $name]
            )->id);
        $role->permissions()->syncWithoutDetaching($permissionIds);

        $user = User::factory()->create(['is_super_admin' => false, 'status' => 1]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function assessmentOf(User $owner): SpeakingAssessment
    {
        $uuid = (string) Str::uuid();
        $path = "speaking-assessments/{$owner->id}/{$uuid}.m4a";
        Storage::disk('local')->put($path, 'audio-bytes');

        return SpeakingAssessment::query()->create([
            'uuid' => $uuid,
            'user_id' => $owner->id,
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'reference_text' => 'I walk to school every morning.',
            'dialect' => 'en-us',
            'status' => SpeakingAssessment::STATUS_QUEUED,
            'audio_path' => $path,
        ]);
    }

    public function test_request_without_token_is_rejected_with_401(): void
    {
        $this->getJson('/api/admin/users')->assertUnauthorized();
    }

    public function test_basic_user_gets_403_on_admin_api(): void
    {
        Sanctum::actingAs($this->basicUser());

        $this->getJson('/api/admin/users')->assertForbidden();
        $this->getJson('/api/admin/roles')->assertForbidden();
        $this->deleteJson('/api/admin/permissions/1')->assertForbidden();
    }

    public function test_super_admin_passes_permission_check_without_any_role(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => 1]);
        $assessment = $this->assessmentOf($admin);
        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/speaking-assessments/{$assessment->uuid}")->assertOk();
    }

    public function test_owner_with_permission_can_view_own_assessment(): void
    {
        $owner = $this->basicUser();
        $assessment = $this->assessmentOf($owner);
        Sanctum::actingAs($owner);

        $this->getJson("/api/admin/speaking-assessments/{$assessment->uuid}")
            ->assertOk()
            ->assertJsonPath('data.id', $assessment->uuid);
    }

    public function test_user_cannot_view_another_users_assessment(): void
    {
        $victim = $this->basicUser();
        $assessment = $this->assessmentOf($victim);
        Sanctum::actingAs($this->basicUser());

        $this->getJson("/api/admin/speaking-assessments/{$assessment->uuid}")->assertNotFound();
    }

    public function test_user_cannot_download_another_users_audio(): void
    {
        $victim = $this->basicUser();
        $assessment = $this->assessmentOf($victim);
        Sanctum::actingAs($this->basicUser());

        $this->getJson("/api/admin/speaking-assessments/{$assessment->uuid}/audio")->assertNotFound();
    }

    public function test_user_cannot_delete_another_users_assessment(): void
    {
        $victim = $this->basicUser();
        $assessment = $this->assessmentOf($victim);
        Sanctum::actingAs($this->basicUser());

        $this->deleteJson("/api/admin/speaking-assessments/{$assessment->uuid}")->assertNotFound();

        $this->assertDatabaseHas('speaking_assessments', ['uuid' => $assessment->uuid]);
        Storage::disk('local')->assertExists($assessment->audio_path);
    }

    public function test_register_ignores_is_super_admin_and_assigns_basic_role(): void
    {
        Role::query()->create(['role_name' => Role::ROLE_BASIC_USER, 'descriptions' => 'Basic user']);

        $this->postJson('/api/admin/auth/register', [
            'name' => 'Mallory',
            'email' => 'mallory@example.com',
            'phone' => '0900000000',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'is_super_admin' => true,
        ])->assertCreated();

        $user = User::query()->where('email', 'mallory@example.com')->firstOrFail();
        $this->assertFalse((bool) $user->is_super_admin);
        $this->assertSame([Role::ROLE_BASIC_USER], $user->roles()->pluck('role_name')->all());
    }
}
