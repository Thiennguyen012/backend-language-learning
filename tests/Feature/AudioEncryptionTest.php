<?php

namespace Tests\Feature;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Models\User;
use App\Services\SpeakingAssessment\AudioEncryptionService;
use App\Services\SpeakingAssessment\OpenPronounceClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Concerns\CreatesSpeakingTables;
use Tests\TestCase;

/**
 * Chương 7: mã hóa dữ liệu giọng nói khi lưu trữ (AES-256-GCM).
 */
class AudioEncryptionTest extends TestCase
{
    use CreatesSpeakingTables;

    private const AUDIO = "RIFF\x00\x01fake-m4a-voice-sample-of-the-learner";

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
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
    }

    protected function tearDown(): void
    {
        $this->dropSpeakingTables();

        parent::tearDown();
    }

    private function upload(string $content = self::AUDIO): TestResponse
    {
        return $this->post('/api/admin/speaking-assessments', [
            'reference_text' => 'I walk to school every morning.',
            'dialect' => 'en-us',
            'idempotency_key' => (string) Str::uuid(),
            'audio' => UploadedFile::fake()->createWithContent('take.m4a', $content),
        ], ['Accept' => 'application/json']);
    }

    private function storedPath(): string
    {
        return SpeakingAssessment::query()->firstOrFail()->audio_path;
    }

    public function test_uploaded_audio_is_encrypted_on_disk(): void
    {
        $this->upload()->assertAccepted();

        $path = $this->storedPath();
        $onDisk = Storage::disk('local')->get($path);

        $this->assertStringEndsWith('.m4a.enc', $path);
        $this->assertStringStartsWith('EAU1', $onDisk);
        $this->assertStringNotContainsString('voice-sample-of-the-learner', $onDisk);
        // 4 byte header + 12 byte IV + ciphertext (cùng độ dài bản rõ) + 16 byte tag
        $this->assertSame(strlen(self::AUDIO) + 32, strlen($onDisk));
    }

    public function test_same_audio_encrypts_differently_each_time(): void
    {
        $service = app(AudioEncryptionService::class);

        $this->assertNotSame($service->encrypt(self::AUDIO), $service->encrypt(self::AUDIO));
    }

    public function test_owner_downloads_original_audio(): void
    {
        $uuid = $this->upload()->assertAccepted()->json('data.id');

        $response = $this->get("/api/admin/speaking-assessments/{$uuid}/audio")->assertOk();

        $this->assertSame(self::AUDIO, $response->getContent());
        $response->assertHeader('Content-Type', 'audio/mp4');
        $this->assertStringContainsString('filename="'.$uuid.'.m4a"', $response->headers->get('Content-Disposition'));
    }

    public function test_tampered_audio_fails_integrity_check(): void
    {
        $this->upload()->assertAccepted();
        $path = $this->storedPath();

        $bytes = Storage::disk('local')->get($path);
        $bytes[20] = chr(ord($bytes[20]) ^ 0x01); // sửa đúng 1 bit trong ciphertext
        Storage::disk('local')->put($path, $bytes);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Audio integrity check failed.');

        app(AudioEncryptionService::class)->read($path);
    }

    public function test_encrypted_file_cannot_be_swapped_to_another_path(): void
    {
        $this->upload()->assertAccepted();
        $path = $this->storedPath();
        $otherPath = 'speaking-assessments/999/'.Str::uuid().'.m4a.enc';
        Storage::disk('local')->copy($path, $otherPath);

        $this->expectException(RuntimeException::class);

        app(AudioEncryptionService::class)->read($otherPath);
    }

    public function test_scoring_service_receives_decrypted_audio(): void
    {
        Http::fake(['openpronounce.test/*' => Http::response(['score' => 87.5, 'transcribe' => 'i walk to school'])]);
        $this->upload()->assertAccepted();

        app(OpenPronounceClient::class)->score(SpeakingAssessment::query()->firstOrFail());

        Http::assertSent(fn (Request $request) => str_contains($request->body(), self::AUDIO)
            && ! str_contains($request->body(), '.enc'));
    }

    public function test_storing_audio_without_encryption_key_is_refused(): void
    {
        config(['services.speaking_audio.encryption_key' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUDIO_ENCRYPTION_KEY');

        app(AudioEncryptionService::class)->encrypt(self::AUDIO);
    }
}
