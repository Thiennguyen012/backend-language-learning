<?php

namespace App\Services\SpeakingAssessment;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use RuntimeException;

/**
 * Bộ chấm mô phỏng chỉ dùng cho môi trường đo cục bộ (SPEAKING_ASSESSMENT_PROVIDER=fixture).
 * Nó xác nhận máy chủ đọc được file M4A rồi trả điểm cố định sau một độ trễ kiểm soát,
 * để đo polling khi chưa có dịch vụ chấm thật. Điểm trả về không đánh giá phát âm.
 */
class FixturePronunciationScorer implements PronunciationScorer
{
    public const SCORE = 80.0;

    // Nhỏ hơn timeout 620 giây của ScoreSpeakingAssessment để job không bị hủy giữa chừng.
    public const MAX_DELAY_SECONDS = 600;

    public function __construct(private AudioEncryptionService $audioStorage) {}

    /** @return array<string, mixed> */
    public function score(SpeakingAssessment $assessment): array
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('The fixture scorer only runs in local or testing environments.');
        }

        $audio = $this->audioStorage->read($assessment->audio_path);

        // Mọi file MP4/M4A bắt đầu bằng hộp "ftyp" ở byte 4–7.
        if (strlen($audio) < 12 || substr($audio, 4, 4) !== 'ftyp') {
            throw new RuntimeException('The fixture scorer received a file that is not M4A.');
        }

        $delay = max(0, min(self::MAX_DELAY_SECONDS, (int) config('services.speaking_fixture.delay_seconds', 90)));
        if ($delay > 0) {
            sleep($delay);
        }

        return [
            'status' => 'success',
            'provider' => 'fixture',
            'version' => 'local-fixture',
            'text_score' => [
                'text' => $assessment->reference_text,
                'score' => self::SCORE,
                'differences' => ['errors' => []],
                'learning_suggestions' => [
                    'Simulated result from the local measurement fixture. Pronunciation was not assessed.',
                ],
                'raw' => [
                    'fixture' => true,
                    'audio_bytes' => strlen($audio),
                    'delay_seconds' => $delay,
                ],
            ],
        ];
    }
}
