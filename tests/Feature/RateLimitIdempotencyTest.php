<?php

namespace Tests\Feature;

use App\Jobs\ScoreSpeakingAssessment;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Chương 6: rate limiting chống brute force/spam và idempotency key chống xử lý trùng.
 */
class RateLimitIdempotencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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

        config([
            'services.speaking_assessment.provider' => 'openpronounce',
            'services.openpronounce.url' => 'http://127.0.0.1:8001',
        ]);
        Storage::fake('local');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        foreach (['speaking_assessments', 'refresh_tokens', 'personal_access_tokens', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function uploadAudio(string $idempotencyKey, string $audioContent): TestResponse
    {
        return $this->post('/api/admin/speaking-assessments', [
            'reference_text' => 'I walk to school every morning.',
            'dialect' => 'en-us',
            'idempotency_key' => $idempotencyKey,
            'audio' => UploadedFile::fake()->createWithContent('take.m4a', $audioContent),
        ], ['Accept' => 'application/json']);
    }

    public function test_login_is_throttled_after_five_failed_attempts(): void
    {
        User::factory()->create(['email' => 'victim@example.com']);

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/admin/auth/login', [
                'email' => 'victim@example.com',
                'password' => "wrong-password-{$i}",
            ])->assertStatus(422);
        }

        $this->postJson('/api/admin/auth/login', [
            'email' => 'victim@example.com',
            'password' => 'wrong-password-6',
        ])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_refresh_is_throttled_after_ten_attempts(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/admin/auth/refresh', ['refresh_token' => Str::random(128)])
                ->assertStatus(422);
        }

        $this->postJson('/api/admin/auth/refresh', ['refresh_token' => Str::random(128)])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_audio_upload_is_throttled_after_five_requests(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        for ($i = 1; $i <= 5; $i++) {
            $this->uploadAudio((string) Str::uuid(), "audio-{$i}")->assertAccepted();
        }

        $this->uploadAudio((string) Str::uuid(), 'audio-6')->assertStatus(429);
        $this->assertDatabaseCount('speaking_assessments', 5);
    }

    public function test_same_idempotency_key_and_same_audio_is_processed_once(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $key = (string) Str::uuid();

        $first = $this->uploadAudio($key, 'same-audio')->assertAccepted()->json('data.id');
        $second = $this->uploadAudio($key, 'same-audio')->assertAccepted()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('speaking_assessments', 1);
        Queue::assertPushed(ScoreSpeakingAssessment::class, 1);
    }

    public function test_fixture_provider_accepts_uploads_only_outside_production(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        config(['services.speaking_assessment.provider' => 'fixture']);

        $this->uploadAudio((string) Str::uuid(), 'fixture-audio')->assertAccepted();

        $this->app->detectEnvironment(fn () => 'production');
        $this->uploadAudio((string) Str::uuid(), 'fixture-audio')->assertServiceUnavailable();
    }

    public function test_reusing_idempotency_key_with_different_audio_returns_409(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $key = (string) Str::uuid();

        $this->uploadAudio($key, 'original-audio')->assertAccepted();
        $this->uploadAudio($key, 'tampered-audio')->assertStatus(409);

        $this->assertDatabaseCount('speaking_assessments', 1);
    }

    public function test_upload_without_idempotency_key_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $this->post('/api/admin/speaking-assessments', [
            'reference_text' => 'I walk to school every morning.',
            'dialect' => 'en-us',
            'audio' => UploadedFile::fake()->createWithContent('take.m4a', 'audio'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');
    }

    public function test_each_route_has_its_own_throttle_counter(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        // 6 lần xem kết quả (giới hạn 60/phút) không được làm tiêu hao lượt upload (giới hạn 5/phút).
        for ($i = 1; $i <= 6; $i++) {
            $this->getJson('/api/admin/speaking-assessments/'.Str::uuid())->assertNotFound();
        }

        $this->uploadAudio((string) Str::uuid(), 'audio-after-polling')->assertAccepted();
    }

    public function test_refresh_throttle_does_not_block_login(): void
    {
        User::factory()->create(['email' => 'student@example.com']);

        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/admin/auth/refresh', ['refresh_token' => Str::random(128)])
                ->assertStatus(422);
        }
        $this->postJson('/api/admin/auth/refresh', ['refresh_token' => Str::random(128)])
            ->assertStatus(429);

        // Hết lượt refresh nhưng người dùng vẫn đăng nhập lại được (login có bộ đếm riêng).
        $this->postJson('/api/admin/auth/login', [
            'email' => 'student@example.com',
            'password' => 'password',
        ])->assertOk();
    }

    public function test_concurrent_duplicate_request_creates_single_assessment(): void
    {
        $user = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($user);
        $key = (string) Str::uuid();
        $winnerUuid = (string) Str::uuid();
        $raced = false;

        // Mô phỏng 2 request song song: ngay sau khi request này kiểm tra "chưa có key",
        // request kia đã kịp ghi bản ghi với cùng idempotency_key và cùng nội dung.
        DB::listen(function (QueryExecuted $query) use (&$raced, $user, $key, $winnerUuid) {
            if ($raced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, '"idempotency_key"')) {
                return;
            }
            $raced = true;
            DB::table('speaking_assessments')->insert([
                'uuid' => $winnerUuid,
                'user_id' => $user->id,
                'idempotency_key' => $key,
                'request_hash' => hash('sha256', implode('|', [
                    'custom', 'I walk to school every morning.', 'en-us', hash('sha256', 'same-audio'),
                ])),
                'reference_text' => 'I walk to school every morning.',
                'dialect' => 'en-us',
                'status' => 'queued',
                'audio_path' => 'speaking-assessments/'.$user->id.'/'.$winnerUuid.'.m4a.enc',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->uploadAudio($key, 'same-audio')
            ->assertAccepted()
            ->assertHeader('X-Idempotent-Replay', 'true')
            ->assertJsonPath('data.id', $winnerUuid);

        $this->assertTrue($raced);
        $this->assertDatabaseCount('speaking_assessments', 1);
        // Request thua cuộc không để lại tệp audio mồ côi và không tạo job chấm điểm thứ hai.
        $this->assertSame([], Storage::disk('local')->allFiles('speaking-assessments'));
        Queue::assertNothingPushed();
    }
}
