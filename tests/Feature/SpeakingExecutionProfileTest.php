<?php

namespace Tests\Feature;

use App\Jobs\ScoreSpeakingAssessment;
use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Models\User;
use App\Services\SpeakingAssessment\PronunciationScorer;
use Illuminate\Http\UploadedFile;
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
        $this->submit(['experiment_id' => 'local-run'])->assertUnprocessable();
        Queue::assertNothingPushed();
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

    public function test_experiment_identity_is_bound_to_the_submission(): void
    {
        config(['services.speaking_assessment.experiments' => true]);
        $this->submit(['experiment_id' => 'first'])->assertAccepted();
        $this->submit(['experiment_id' => 'second'])->assertConflict();
    }
}
