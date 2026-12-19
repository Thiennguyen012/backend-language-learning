<?php

namespace App\Services\SpeakingAssessment;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Cầu nối giữa Laravel queue và container OpenPronounce chạy nội bộ. */
class OpenPronounceClient implements PronunciationScorer
{
    public function __construct(private AudioEncryptionService $audioStorage) {}

    /** @return array<string, mixed> */
    public function score(SpeakingAssessment $assessment): array
    {
        // Audio được lưu dạng mã hóa; chỉ giải mã trong bộ nhớ ngay trước khi gửi sang AI service.
        $audio = $this->audioStorage->read($assessment->audio_path);

        $baseUrl = rtrim((string) config('services.openpronounce.url'), '/');
        $lang = str_starts_with($assessment->dialect, 'fr-') ? 'fr'
            : (str_starts_with($assessment->dialect, 'es-') ? 'es' : 'en');

        try {
            // Endpoint này chỉ chấm phát âm một câu, không dùng luồng đánh giá speaking level.
            $response = Http::connectTimeout(10)
                ->timeout((int) config('services.openpronounce.timeout', 600))
                ->attach('file', $audio, $this->audioStorage->originalName($assessment->audio_path))
                ->post($baseUrl.'/pronunciation', [
                    'expected_text' => $assessment->reference_text,
                    'lang' => $lang,
                    'execution_profile' => $assessment->execution_profile ?? 'legacy',
                    'feedback_schedule' => $assessment->feedback_schedule ?? 'serial',
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('OpenPronounce connection failed.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('OpenPronounce returned HTTP '.$response->status().'.');
        }

        $payload = $response->json();

        if (! is_array($payload) || ! is_numeric($payload['score'] ?? null)) {
            throw new RuntimeException('OpenPronounce returned an invalid assessment response.');
        }

        // Chuẩn hóa response để Resource và Android không phụ thuộc trực tiếp format OpenPronounce.
        $execution = $payload['execution'] ?? null;
        unset($payload['execution']);

        return [
            'execution' => is_array($execution) ? $execution : null,
            'status' => 'success',
            'provider' => 'openpronounce',
            'version' => 'self-hosted',
            'text_score' => [
                'text' => $payload['transcribe'] ?? null,
                'score' => (float) $payload['score'],
                'differences' => $payload['differences'] ?? [],
                'learning_suggestions' => $payload['learning_suggestions'] ?? [],
                'acoustic_distance' => $payload['acoustic_distance'] ?? null,
                'prosody' => $payload['prosody'] ?? null,
                'raw' => $payload,
            ],
        ];
    }
}
