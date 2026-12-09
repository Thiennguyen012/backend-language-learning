<?php

namespace Tests\Feature;

use App\Models\SpeakingAssessment\SpeakingLevelAssessment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesSpeakingTables;
use Tests\TestCase;

/**
 * Chương 6: quota theo ngày cho các API chấm điểm tốn chi phí.
 */
class DailyQuotaTest extends TestCase
{
    use CreatesSpeakingTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSpeakingTables();
        config([
            'services.speaking_assessment.provider' => 'openpronounce',
            'services.openpronounce.url' => 'http://openpronounce.test',
        ]);
        Storage::fake('local');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->dropSpeakingTables();

        parent::tearDown();
    }

    private function actingAsLearner(): User
    {
        $user = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function upload(?string $key = null, string $audio = 'voice'): TestResponse
    {
        return $this->post('/api/admin/speaking-assessments', [
            'reference_text' => 'I walk to school every morning.',
            'dialect' => 'en-us',
            'idempotency_key' => $key ?? (string) Str::uuid(),
            'audio' => UploadedFile::fake()->createWithContent('take.m4a', $audio),
        ], ['Accept' => 'application/json']);
    }

    public function test_pronunciation_quota_blocks_after_daily_limit(): void
    {
        config(['quota.daily.pronunciation' => 3]);
        $this->actingAsLearner();

        $this->upload(audio: 'a1')->assertAccepted()->assertHeader('X-Quota-Remaining', '2');
        $this->upload(audio: 'a2')->assertAccepted()->assertHeader('X-Quota-Remaining', '1');
        $this->upload(audio: 'a3')->assertAccepted()->assertHeader('X-Quota-Remaining', '0');

        $this->upload(audio: 'a4')
            ->assertStatus(429)
            ->assertJsonPath('message', 'Daily quota exceeded.')
            ->assertJsonPath('data.limit', 3)
            ->assertHeader('Retry-After');
        $this->assertDatabaseCount('speaking_assessments', 3);
    }

    public function test_idempotent_replay_does_not_consume_quota(): void
    {
        config(['quota.daily.pronunciation' => 2]);
        $this->actingAsLearner();
        $key = (string) Str::uuid();

        $this->upload($key, 'same')->assertAccepted()->assertHeader('X-Quota-Remaining', '1');
        $this->upload($key, 'same')->assertAccepted()->assertHeader('X-Quota-Remaining', '1');
        $this->upload(audio: 'other')->assertAccepted()->assertHeader('X-Quota-Remaining', '0');
    }

    public function test_quota_is_counted_per_user(): void
    {
        config(['quota.daily.pronunciation' => 1]);

        $this->actingAsLearner();
        $this->upload()->assertAccepted();
        $this->upload()->assertStatus(429);

        $this->actingAsLearner();
        $this->upload()->assertAccepted();
    }

    public function test_quota_resets_the_next_day(): void
    {
        config(['quota.daily.pronunciation' => 1]);
        $this->actingAsLearner();

        $this->upload()->assertAccepted();
        $this->upload()->assertStatus(429);

        $this->travelTo(now()->addDay()->startOfDay()->addMinutes(5));
        $this->upload()->assertAccepted();
    }

    public function test_speaking_level_quota_blocks_extra_answers(): void
    {
        config(['quota.daily.speaking_level' => 1]);
        $user = $this->actingAsLearner();

        $questions = collect([1, 2])->map(fn () => SpeakingLevelAssessment::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'topic' => 'technology',
            'question' => 'How has technology changed the way you learn?',
            'status' => SpeakingLevelAssessment::STATUS_AWAITING_ANSWER,
        ]));

        foreach ([202, 429] as $i => $expected) {
            $this->post("/api/admin/speaking-level-assessments/{$questions[$i]->uuid}/answer", [
                'audio' => UploadedFile::fake()->createWithContent('answer.m4a', 'voice'),
            ], ['Accept' => 'application/json'])->assertStatus($expected);
        }
    }
}
