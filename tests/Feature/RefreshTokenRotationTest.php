<?php

namespace Tests\Feature;

use App\Models\RefreshToken\RefreshToken;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class RefreshTokenRotationTest extends TestCase
{
    private const LOGIN_URL = '/api/admin/auth/login';

    private const REFRESH_URL = '/api/admin/auth/refresh';

    protected function setUp(): void
    {
        parent::setUp();

        // Một số migration cũ dùng cú pháp MySQL nên chỉ dựng các bảng cần thiết cho auth.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('remember_token', 100)->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->unsignedTinyInteger('status')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });

        (require database_path('migrations/2026_03_19_105919_create_personal_access_tokens_table.php'))->up();
        (require database_path('migrations/2026_06_04_163827_create_refresh_tokens_table.php'))->up();
        (require database_path('migrations/2026_12_07_000000_add_rotation_columns_to_refresh_tokens_table.php'))->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('refresh_tokens');
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    private function login(): array
    {
        User::factory()->create([
            'email' => 'rotation@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        return $this->postJson(self::LOGIN_URL, [
            'email' => 'rotation@example.com',
            'password' => 'secret-password',
            'device_name' => 'Pixel',
        ])->assertOk()->json('data');
    }

    public function test_refresh_issues_new_refresh_token_and_revokes_old_one(): void
    {
        $login = $this->login();

        $refreshed = $this->postJson(self::REFRESH_URL, [
            'refresh_token' => $login['refresh_token'],
        ])->assertOk()->json('data');

        $this->assertNotSame($login['refresh_token'], $refreshed['refresh_token']);
        $this->assertNotSame($login['access_token'], $refreshed['access_token']);

        $old = RefreshToken::query()->where('token', hash('sha256', $login['refresh_token']))->firstOrFail();
        $new = RefreshToken::query()->where('token', hash('sha256', $refreshed['refresh_token']))->firstOrFail();

        $this->assertTrue($old->is_revoked);
        $this->assertSame($new->id, $old->replaced_by_id);
        $this->assertSame($old->family_id, $new->family_id);
        $this->assertSame('Pixel', $new->device_name);

        // Access token cũ bị xóa, access token mới còn hiệu lực.
        $this->assertNull(PersonalAccessToken::findToken($login['access_token']));
        $this->assertNotNull(PersonalAccessToken::findToken($refreshed['access_token']));
    }

    public function test_new_refresh_token_can_be_rotated_again(): void
    {
        $login = $this->login();

        $first = $this->postJson(self::REFRESH_URL, ['refresh_token' => $login['refresh_token']])
            ->assertOk()->json('data');

        $this->postJson(self::REFRESH_URL, ['refresh_token' => $first['refresh_token']])
            ->assertOk();
    }

    public function test_reusing_rotated_refresh_token_revokes_whole_family(): void
    {
        $login = $this->login();

        $refreshed = $this->postJson(self::REFRESH_URL, ['refresh_token' => $login['refresh_token']])
            ->assertOk()->json('data');

        // Kẻ tấn công dùng lại token cũ đã bị xoay vòng.
        $this->postJson(self::REFRESH_URL, ['refresh_token' => $login['refresh_token']])
            ->assertStatus(422);

        // Token hợp lệ hiện tại của người dùng cũng bị thu hồi.
        $this->postJson(self::REFRESH_URL, ['refresh_token' => $refreshed['refresh_token']])
            ->assertStatus(422);

        $this->assertSame(0, RefreshToken::query()->where('is_revoked', false)->count());
        $this->assertNull(PersonalAccessToken::findToken($refreshed['access_token']));
    }

    public function test_reuse_does_not_affect_other_device_sessions(): void
    {
        $deviceA = $this->login();
        $deviceB = $this->postJson(self::LOGIN_URL, [
            'email' => 'rotation@example.com',
            'password' => 'secret-password',
            'device_name' => 'Tablet',
        ])->assertOk()->json('data');

        $this->postJson(self::REFRESH_URL, ['refresh_token' => $deviceA['refresh_token']])->assertOk();
        $this->postJson(self::REFRESH_URL, ['refresh_token' => $deviceA['refresh_token']])->assertStatus(422);

        $this->postJson(self::REFRESH_URL, ['refresh_token' => $deviceB['refresh_token']])->assertOk();
    }

    public function test_unknown_refresh_token_is_rejected(): void
    {
        $this->postJson(self::REFRESH_URL, ['refresh_token' => str_repeat('x', 128)])
            ->assertStatus(422);
    }

    public function test_logout_revokes_refresh_token_of_that_session(): void
    {
        $login = $this->login();

        $this->withToken($login['access_token'])
            ->postJson('/api/admin/auth/logout', ['refresh_token' => $login['refresh_token']])
            ->assertOk();

        $this->postJson(self::REFRESH_URL, ['refresh_token' => $login['refresh_token']])
            ->assertStatus(422);
    }
}
