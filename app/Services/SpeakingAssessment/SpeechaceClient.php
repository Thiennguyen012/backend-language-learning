<?php

namespace App\Services\SpeakingAssessment;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SpeechaceClient implements PronunciationScorer
{
    public function __construct(private AudioEncryptionService $audioStorage) {}

    /**
     * @throws ConnectionException
     */
    public function score(SpeakingAssessment $assessment): array
    {
        // Giải mã trong bộ nhớ ngay trước khi gửi sang Speechace.
        $audio = $this->audioStorage->read($assessment->audio_path);

        $baseUrl = rtrim((string) config('services.speechace.base_url'), '/');
        $query = http_build_query([
            'key' => config('services.speechace.api_key'),
            'dialect' => $assessment->dialect,
            'user_id' => hash_hmac('sha256', (string) $assessment->user_id, (string) config('app.key')),
        ]);
        $url = $baseUrl.'/api/scoring/text/v9/json?'.$query;

        $body = [
            'text' => $assessment->reference_text,
            'question_info' => $assessment->uuid,
            'no_mc' => '1',
        ];

        if (config('services.speechace.include_fluency')) {
            $body['include_fluency'] = '1';
        }

        try {
            $response = Http::connectTimeout(10)
                ->timeout(40)
                ->asMultipart()
                ->attach('user_audio_file', $audio, $this->audioStorage->originalName($assessment->audio_path))
                ->post($url, $body);
        } catch (ConnectionException) {
            throw new RuntimeException('Speechace connection failed.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('Speechace returned HTTP '.$response->status().'.');
        }

        $payload = $response->json();

        if (! is_array($payload) || ($payload['status'] ?? null) !== 'success' || ! is_array($payload['text_score'] ?? null)) {
            throw new RuntimeException('Speechace returned an invalid assessment response.');
        }

        return $payload;
    }
}
