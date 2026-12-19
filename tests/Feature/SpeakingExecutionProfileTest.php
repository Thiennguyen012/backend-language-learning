<?php

namespace Tests\Feature;

use App\Jobs\ScoreSpeakingAssessment;
use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Models\User;
use App\Services\SpeakingAssessment\PronunciationScorer;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesSpeakingTables;
use Tests\TestCase;

class SpeakingExecutionProfileTest extends TestCase
{
    use CreatesSpeakingTables;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSpeakingTables();
        Storage::fake('local');
        Queue::fake();
        config(['services.speaking_assessment.provider' => 'openpronounce',
            'services.openpronounce.url' => 'http://localhost:8001']);
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->key = (string) Str::uuid();
    }

    protected function tearDown(): void
    {
        $this->dropSpeakingTables();
        parent::tearDown();
    }

    private function submit(array $fields = [])
    {
        return $this->post('/api/admin/speaking-assessments', $fields + [
            'idempotency_key' => $this->key,
            'reference_text' => 'Good morning',
            'dialect' => 'en-us',
            'audio' => UploadedFile::fake()->createWithContent('answer.m4a', 'sample'),
        ], ['Accept' => 'application/json']);
    }

    public function test_defaults_replay_and_ownership(): void
    {
        $response = $this->submit()->assertAccepted()->assertJsonStructure(['data' => ['execution']])
            ->assertJsonPath('data.execution', null);
        $id = $response->json('data.id');
        $this->assertDatabaseHas('speaking_assessments', ['uuid' => $id, 'execution_profile' => 'legacy', 'feedback_schedule' => 'serial']);
        $this->submit(['execution_profile' => 'legacy', 'feedback_schedule' => 'serial'])
            ->assertAccepted()->assertHeader('X-Idempotent-Replay', 'true')->assertJsonPath('data.id', $id);
        $this->submit(['reference_text' => 'Good evening'])->assertConflict();
        Queue::assertPushed(ScoreSpeakingAssessment::class, 1);
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->getJson('/api/admin/speaking-assessments/'.$id)->assertNotFound();
    }

    public function test_unavailable_or_unknown_experiments_are_rejected(): void
    {
        foreach ([['execution_profile' => 'adaptive'], ['execution_profile' => 'server_pcm_v1'],
            ['feedback_schedule' => 'parallel2'], ['experiment_id' => 'local-run']] as $fields) {
            $this->submit($fields)->assertUnprocessable()->assertJsonValidationErrors(array_keys($fields));
        }
        config(['services.speaking_assessment.experiments' => true, 'services.speaking_assessment.provider' => 'fixture']);
        $this->submit(['experiment_id' => 'local-run', 'feedback_schedule' => 'parallel2'])
            ->assertUnprocessable()->assertJsonValidationErrors(['experiment_id', 'feedback_schedule']);
        Queue::assertNothingPushed();
    }

    public function test_parallel_schedule_replay_forwarding_and_metrics(): void
    {
        config(['services.speaking_assessment.experiments' => true]);
        $this->submit(['feedback_schedule' => 'parallel3'])->assertUnprocessable()->assertJsonValidationErrors('feedback_schedule');
        $fields = ['feedback_schedule' => 'parallel2'];
        $id = $this->submit($fields)->assertAccepted()->json('data.id');
        $this->submit($fields)->assertAccepted()->assertHeader('X-Idempotent-Replay', 'true');
        $this->submit(['feedback_schedule' => 'serial'])->assertConflict();
        Queue::assertPushed(ScoreSpeakingAssessment::class, 1);
        $assessment = SpeakingAssessment::where('uuid', $id)->firstOrFail();
        Http::fake(['*/pronunciation' => Http::response([
            'score' => 82,
            'transcribe' => 'Good morning',
            'execution' => [
                'feedback_schedule' => 'parallel2',
                'timing' => ['ipa_ms' => 1.5, 'service_ms' => 8.25],
                'ipa' => ['lookup_count' => 3, 'max_concurrency' => 2],
            ],
        ])]);
        (new ScoreSpeakingAssessment($assessment->id))->handle(app(PronunciationScorer::class));
        Http::assertSent(fn ($request) => str_contains($request->body(), 'name="feedback_schedule"')
            && str_contains($request->body(), 'parallel2'));
        $this->getJson('/api/admin/speaking-assessments/'.$id)->assertOk()
            ->assertJsonPath('data.execution.feedback_schedule', 'parallel2')
            ->assertJsonPath('data.execution.ipa.lookup_count', 3)
            ->assertJsonPath('data.execution.ipa.max_concurrency', 2)
            ->assertJsonPath('data.execution.timing.ipa_ms', 1.5)
            ->assertJsonPath('data.execution.timing.service_ms', 8.25)
            ->assertJsonPath('data.result.text_score.score', 82);
    }

    public function test_job_keeps_unknown_service_times_null_for_an_older_scorer(): void
    {
        $id = $this->submit()->assertAccepted()->json('data.id');
        $assessment = SpeakingAssessment::where('uuid', $id)->firstOrFail();
        $client = $this->mock(PronunciationScorer::class);
        $client->shouldReceive('score')->once()->andReturn(['text_score' => ['score' => 88]]);
        (new ScoreSpeakingAssessment($assessment->id))->handle($client);
        $this->getJson('/api/admin/speaking-assessments/'.$id)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.result.text_score.score', 88)
            ->assertJsonStructure(['data' => ['execution' => ['timing' => ['decode_ms', 'service_ms', 'job_ms']]]])
            ->assertJsonPath('data.execution.timing.decode_ms', null)
            ->assertJsonPath('data.execution.timing.service_ms', null);
        $this->assertGreaterThanOrEqual(0, $assessment->fresh()->execution_metrics['timing']['job_ms']);
    }

    public function test_queue_wait_ends_before_the_assessment_is_retrieved(): void
    {
        $id = $this->submit()->assertAccepted()->json('data.id');
        $assessment = SpeakingAssessment::where('uuid', $id)->firstOrFail();
        $job = new ScoreSpeakingAssessment($assessment->id);
        $retrievedAt = null;
        $retrievalMs = null;
        SpeakingAssessment::retrieved(function () use (&$retrievedAt, &$retrievalMs) {
            if ($retrievedAt !== null) {
                return;
            }
            $retrievedAt = microtime(true);
            $start = hrtime(true);
            // Simulate slow hydration only inside this boundary test.
            usleep(20_000);
            $retrievalMs = (hrtime(true) - $start) / 1_000_000;
        });
        $client = $this->mock(PronunciationScorer::class);
        $client->shouldReceive('score')->once()->andReturn(['text_score' => ['score' => 88]]);
        $job->handle($client);
        $timing = $assessment->fresh()->execution_metrics['timing'];
        $this->assertNotNull($timing['queue_ms']);
        $this->assertLessThanOrEqual(($retrievedAt - $job->queuedAt) * 1000, $timing['queue_ms']);
        $this->assertGreaterThanOrEqual($retrievalMs, $timing['job_ms']);
    }

    public function test_backwards_queue_clock_is_unknown(): void
    {
        $id = $this->submit()->assertAccepted()->json('data.id');
        $assessment = SpeakingAssessment::where('uuid', $id)->firstOrFail();
        $job = new ScoreSpeakingAssessment($assessment->id);
        $job->queuedAt = microtime(true) + 60;
        $client = $this->mock(PronunciationScorer::class);
        $client->shouldReceive('score')->once()->andReturn(['text_score' => ['score' => 88]]);
        $job->handle($client);
        $this->assertNull($assessment->fresh()->execution_metrics['timing']['queue_ms']);
    }

    public function test_failed_redelivery_retains_only_its_own_metrics(): void
    {
        $id = $this->submit()->assertAccepted()->json('data.id');
        $assessment = SpeakingAssessment::where('uuid', $id)->firstOrFail();
        $assessment->update(['execution_metrics' => ['attempt' => 1, 'timing' => ['scoring_ms' => 99]]]);
        $job = new ScoreSpeakingAssessment($assessment->id);
        $delivery = $this->mock(Job::class);
        $delivery->shouldReceive('attempts')->once()->andReturn(2);
        $job->setJob($delivery);
        $failure = new \RuntimeException('Scoring unavailable.');
        $client = $this->mock(PronunciationScorer::class);
        $client->shouldReceive('score')->once()->andThrow($failure);
        try {
            $job->handle($client);
            $this->fail('Expected scorer failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $job->failed($exception);
        }
        $assessment->refresh();
        $this->assertSame('failed', $assessment->status);
        $metrics = $assessment->execution_metrics;
        $this->assertSame(2, $metrics['attempt']);
        $this->assertNull($metrics['timing']['queue_ms']);
        $this->assertNull($metrics['timing']['scoring_ms']);
        $this->assertGreaterThanOrEqual(0, $metrics['timing']['job_ms']);
    }

    public function test_pcm_profile_replays_only_the_same_request(): void
    {
        config(['services.speaking_assessment.experiments' => true]);
        $wav = 'RIFF'.pack('V', 38).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 44100, 88200, 2, 16).'data'.pack('Vv', 2, 0);
        $fields = ['execution_profile' => 'server_pcm_v1', 'audio' => UploadedFile::fake()->createWithContent('input.wav', $wav)];
        $id = $this->submit($fields)->assertAccepted()->json('data.id');
        $this->assertDatabaseHas('speaking_assessments', ['uuid' => $id, 'execution_profile' => 'server_pcm_v1']);
        $this->submit($fields)->assertAccepted()->assertHeader('X-Idempotent-Replay', 'true');
        $this->submit(['execution_profile' => 'legacy'] + $fields)->assertConflict();
        Queue::assertPushed(ScoreSpeakingAssessment::class, 1);
    }

    public function test_experimental_audio_requires_matching_container_and_extension(): void
    {
        config(['services.speaking_assessment.experiments' => true]);
        foreach (['local_aac_v1' => 'm4a', 'server_pcm_v1' => 'wav'] as $profile => $extension) {
            foreach (['RIFF', 'ftyp mp4a mdat'] as $invalid) {
                $file = UploadedFile::fake()->createWithContent('audio.'.$extension, $invalid);
                $this->submit(['execution_profile' => $profile, 'audio' => $file])
                    ->assertUnprocessable()->assertJsonValidationErrors('audio');
            }
        }
        Queue::assertNothingPushed();
    }

    public function test_android_aac_container_and_extended_mdat_size(): void
    {
        config(['services.speaking_assessment.experiments' => true]);
        // Only the ISO box layout is tested here. Real AAC decoding is covered on the emulator.
        $box = static fn (string $name, string $bytes) => pack('N', 8 + strlen($bytes)).$name.$bytes;
        $esds = $box('esds', hex2bin('000000000319000000041140150003000000fa000000fa0005021208060102'));
        $audio = $box('mp4a', str_repeat("\0", 16).pack('nnNN', 1, 16, 0, 44100 << 16).$esds);
        $description = $box('stsd', pack('NN', 0, 1).$audio);
        $timing = $box('mdhd', str_repeat("\0", 12).pack('NN', 44100, 44100));
        $media = $box('mdia', $timing.$box('minf', $box('stbl', $description)));
        $bytes = $box('ftyp', 'mp42').$box('moov', $box('trak', $media)).pack('Na4J', 1, 'mdat', 17)."\0";
        $fields = ['execution_profile' => 'local_aac_v1'];
        $this->submit($fields + ['audio' => UploadedFile::fake()->createWithContent('answer.m4a', $bytes)])->assertAccepted();
        $this->submit($fields + ['audio' => UploadedFile::fake()->createWithContent('answer.wav', $bytes)])
            ->assertUnprocessable()->assertJsonValidationErrors('audio');
        $damaged = str_replace("\x12\x08", "\x11\x90", $bytes);
        $this->submit($fields + ['audio' => UploadedFile::fake()->createWithContent('answer.m4a', $damaged)])
            ->assertUnprocessable()->assertJsonValidationErrors('audio');
    }

    public function test_experiment_identity_is_bound_to_the_submission(): void
    {
        config(['services.speaking_assessment.experiments' => true]);
        $this->submit(['experiment_id' => 'first'])->assertAccepted();
        $this->submit(['experiment_id' => 'second'])->assertConflict();
    }
}
