<?php

namespace Tests\Feature;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Models\User;
use App\Services\SpeakingAssessment\AudioEncryptionService;
use App\Services\User\UserService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesSpeakingTables;
use Tests\TestCase;

/**
 * Chương 7: thời hạn lưu và xóa dữ liệu giọng nói.
 */
class AudioRetentionTest extends TestCase
{
    use CreatesSpeakingTables;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSpeakingTables();
        config([
            'services.speaking_assessment.provider' => 'openpronounce',
            'services.openpronounce.url' => 'http://openpronounce.test',
            'services.speaking_audio.retention_days' => 30,
        ]);
        Storage::fake('local');
        Queue::fake();
        $this->user = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        $this->dropSpeakingTables();

        parent::tearDown();
    }

    private function assessment(string $status, ?\DateTimeInterface $expiresAt): SpeakingAssessment
    {
        $uuid = (string) Str::uuid();
        $path = "speaking-assessments/{$this->user->id}/{$uuid}.m4a.enc";
        Storage::disk('local')->put($path, app(AudioEncryptionService::class)->encrypt('voice', $path));

        return SpeakingAssessment::query()->create([
            'uuid' => $uuid,
            'user_id' => $this->user->id,
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'reference_text' => 'I walk to school every morning.',
            'dialect' => 'en-us',
            'status' => $status,
            'audio_path' => $path,
            'audio_expires_at' => $expiresAt,
            'result' => ['text_score' => ['score' => 87.5]],
        ]);
    }

    public function test_upload_sets_expiry_from_retention_days(): void
    {
        $this->freezeSecond();

        $this->post('/api/admin/speaking-assessments', [
            'reference_text' => 'I walk to school every morning.',
            'dialect' => 'en-us',
            'idempotency_key' => (string) Str::uuid(),
            'audio' => UploadedFile::fake()->createWithContent('take.m4a', 'voice'),
        ], ['Accept' => 'application/json'])->assertAccepted();

        $this->assertTrue(SpeakingAssessment::query()->firstOrFail()->audio_expires_at->equalTo(now()->addDays(30)));
    }

    public function test_prune_deletes_expired_audio_but_keeps_scores(): void
    {
        $expired = $this->assessment(SpeakingAssessment::STATUS_COMPLETED, now()->subDay());
        $fresh = $this->assessment(SpeakingAssessment::STATUS_COMPLETED, now()->addDays(10));

        $this->artisan('speaking-audio:prune')
            ->expectsOutput('Deleted 1 expired speaking audio file(s).')
            ->assertSuccessful();

        Storage::disk('local')->assertMissing($expired->audio_path);
        Storage::disk('local')->assertExists($fresh->audio_path);
        $expired->refresh();
        $this->assertNotNull($expired->audio_deleted_at);
        $this->assertSame(87.5, $expired->result['text_score']['score']);
    }

    public function test_prune_skips_audio_still_being_scored(): void
    {
        $queued = $this->assessment(SpeakingAssessment::STATUS_QUEUED, now()->subDay());

        $this->artisan('speaking-audio:prune')->assertSuccessful();

        Storage::disk('local')->assertExists($queued->audio_path);
        $this->assertNull($queued->refresh()->audio_deleted_at);
    }

    public function test_expired_audio_download_returns_410(): void
    {
        $expired = $this->assessment(SpeakingAssessment::STATUS_COMPLETED, now()->subDay());
        $this->artisan('speaking-audio:prune')->assertSuccessful();

        $this->getJson("/api/admin/speaking-assessments/{$expired->uuid}/audio")->assertStatus(410);
    }

    public function test_user_can_delete_own_assessment_and_audio(): void
    {
        $assessment = $this->assessment(SpeakingAssessment::STATUS_COMPLETED, now()->addDays(10));

        $this->deleteJson("/api/admin/speaking-assessments/{$assessment->uuid}")->assertOk();

        Storage::disk('local')->assertMissing($assessment->audio_path);
        $this->assertDatabaseMissing('speaking_assessments', ['uuid' => $assessment->uuid]);
    }

    public function test_deleting_account_removes_voice_data(): void
    {
        $assessment = $this->assessment(SpeakingAssessment::STATUS_COMPLETED, now()->addDays(10));

        app(UserService::class)->delete($this->user);

        Storage::disk('local')->assertMissing($assessment->audio_path);
        $this->assertNotNull($assessment->refresh()->audio_deleted_at);
        $this->assertSoftDeleted('users', ['id' => $this->user->id]);
    }
}
