<?php

namespace Tests\Feature;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Services\SpeakingAssessment\FixturePronunciationScorer;
use App\Services\SpeakingAssessment\PronunciationScorer;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class FixturePronunciationScorerTest extends TestCase
{
    // 4 + 4 + 4 + 4 + 11 = 27 byte, bắt đầu bằng hộp ftyp như file M4A thật.
    private const M4A_LIKE = "\0\0\0\x18ftypM4A \0\0\0\0audio-bytes";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'services.speaking_assessment.provider' => 'fixture',
            'services.speaking_assessment.storage_disk' => 'local',
            'services.speaking_fixture.delay_seconds' => 0,
        ]);
    }

    public function test_it_returns_a_labelled_result_for_a_valid_m4a(): void
    {
        Storage::disk('local')->put('sample.m4a', self::M4A_LIKE);

        $result = app(PronunciationScorer::class)->score($this->assessment('sample.m4a'));

        $this->assertInstanceOf(FixturePronunciationScorer::class, app(PronunciationScorer::class));
        $this->assertSame('success', $result['status']);
        $this->assertSame('fixture', $result['provider']);
        $this->assertSame('I like tea.', $result['text_score']['text']);
        $this->assertSame(80.0, $result['text_score']['score']);
        $this->assertSame(['errors' => []], $result['text_score']['differences']);
        $this->assertNotEmpty($result['text_score']['learning_suggestions']);
        $this->assertTrue($result['text_score']['raw']['fixture']);
        $this->assertSame(27, $result['text_score']['raw']['audio_bytes']);
        $this->assertSame(0, $result['text_score']['raw']['delay_seconds']);
    }

    public function test_it_rejects_a_file_that_is_not_m4a(): void
    {
        Storage::disk('local')->put('broken.m4a', 'not an audio file');

        $this->expectException(RuntimeException::class);

        app(PronunciationScorer::class)->score($this->assessment('broken.m4a'));
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        Storage::disk('local')->put('sample.m4a', self::M4A_LIKE);
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(RuntimeException::class);

        app(FixturePronunciationScorer::class)->score($this->assessment('sample.m4a'));
    }

    private function assessment(string $path): SpeakingAssessment
    {
        return new SpeakingAssessment([
            'audio_path' => $path,
            'reference_text' => 'I like tea.',
            'dialect' => 'en-us',
        ]);
    }
}
