<?php

namespace Tests\Feature;

use App\Jobs\ScoreSpeakingAssessment;
use App\Models\SpeakingAssessment\PronunciationSentence;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PronunciationSentenceApiTest extends TestCase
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
        Schema::create('pronunciation_sentences', function (Blueprint $table) {
            $table->id();
            $table->string('text', 500);
            $table->string('level', 2);
            $table->string('dialect', 10)->default('en-us');
            $table->string('topic', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('usage_count')->default(0);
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

        Sanctum::actingAs(User::factory()->create([
            'is_super_admin' => true,
            'status' => 1,
        ]));
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('speaking_assessments');
        Schema::dropIfExists('pronunciation_sentences');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_it_returns_an_active_a2_or_b1_sentence_and_excludes_the_current_one(): void
    {
        $excluded = PronunciationSentence::query()->create([
            'text' => 'I walk to school every morning.',
            'level' => 'A2',
            'dialect' => 'en-us',
            'topic' => 'daily-life',
            'is_active' => true,
        ]);
        PronunciationSentence::query()->create([
            'text' => 'Although it was raining, we enjoyed the trip.',
            'level' => 'B1',
            'dialect' => 'en-us',
            'topic' => 'travel',
            'is_active' => true,
        ]);
        PronunciationSentence::query()->create([
            'text' => 'This inactive sentence must not be returned.',
            'level' => 'A2',
            'dialect' => 'en-us',
            'is_active' => false,
        ]);

        $this->getJson('/api/admin/pronunciation-sentences/random?exclude_id='.$excluded->id)
            ->assertOk()
            ->assertJsonPath('data.level', 'B1')
            ->assertJsonPath('data.text', 'Although it was raining, we enjoyed the trip.')
            ->assertJsonStructure(['data' => ['id', 'text', 'level', 'dialect', 'topic']]);
    }

    public function test_it_uses_the_server_sentence_when_submitting_audio(): void
    {
        Storage::fake('local');
        Queue::fake();
        config([
            'services.speaking_assessment.provider' => 'openpronounce',
            'services.openpronounce.url' => 'http://127.0.0.1:8001',
            'services.speechace.storage_disk' => 'local',
        ]);

        $sentence = PronunciationSentence::query()->create([
            'text' => 'We should leave early to avoid heavy traffic.',
            'level' => 'B1',
            'dialect' => 'en-us',
            'topic' => 'travel',
            'is_active' => true,
        ]);

        $this->post('/api/admin/speaking-assessments', [
            'sentence_id' => $sentence->id,
            'idempotency_key' => (string) Str::uuid(),
            'audio' => UploadedFile::fake()->createWithContent('answer.m4a', 'audio-content'),
        ], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('data.sentence_id', $sentence->id)
            ->assertJsonPath('data.reference_text', $sentence->text);

        $this->assertDatabaseHas('speaking_assessments', [
            'pronunciation_sentence_id' => $sentence->id,
            'reference_text' => $sentence->text,
            'dialect' => 'en-us',
        ]);
        Queue::assertPushed(ScoreSpeakingAssessment::class);
    }
}
