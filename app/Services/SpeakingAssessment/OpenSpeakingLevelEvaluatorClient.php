<?php

namespace App\Services\SpeakingAssessment;

use App\Models\SpeakingAssessment\SpeakingLevelAssessment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenSpeakingLevelEvaluatorClient implements SpeakingLevelEvaluator
{
    public function __construct(private AudioEncryptionService $audioStorage) {}

    public function evaluate(SpeakingLevelAssessment $assessment): array
    {
        // Giải mã trong bộ nhớ; bản rõ không được ghi lại xuống disk.
        $audio = $this->audioStorage->read($assessment->audio_path);

        try {
            $response = Http::connectTimeout(10)
                ->timeout((int) config('services.openpronounce.timeout', 600))
                ->attach('file', $audio, $this->audioStorage->originalName($assessment->audio_path))
                ->post(rtrim((string) config('services.openpronounce.url'), '/').'/speaking-level', [
                    'question' => $assessment->question,
                    'topic' => $assessment->topic,
                    'lang' => 'en',
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Speaking evaluator connection failed.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('Speaking evaluator returned HTTP '.$response->status().'.');
        }

        $payload = $response->json();

        if (! is_array($payload) || ! is_string($payload['transcript'] ?? null) || ! is_numeric($payload['overall_score'] ?? null)) {
            throw new RuntimeException('Speaking evaluator returned an invalid response.');
        }

        return $payload;
    }
}
