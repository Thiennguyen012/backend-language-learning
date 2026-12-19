<?php

namespace App\Jobs;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Services\SpeakingAssessment\PronunciationScorer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Xử lý chấm phát âm ở background để request upload không phải chờ model AI.
 * Luồng trạng thái: queued -> processing -> completed; lỗi cuối cùng chuyển thành failed.
 */
class ScoreSpeakingAssessment implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 620;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30];

    public ?float $queuedAt = null;

    public function __construct(public int $assessmentId)
    {
        $this->queuedAt = microtime(true);
        $this->onQueue('speech-assessments');
    }

    public function handle(PronunciationScorer $client): void
    {
        $started = hrtime(true);
        $enteredAt = microtime(true);
        $assessment = SpeakingAssessment::query()->find($this->assessmentId);

        if (! $assessment || in_array($assessment->status, [
            SpeakingAssessment::STATUS_COMPLETED,
            SpeakingAssessment::STATUS_FAILED,
        ], true)) {
            return;
        }

        $attempt = $this->attempts();
        // A retried Laravel job does not carry the timestamp of its latest release.
        $queueMs = $attempt === 1 && $this->queuedAt !== null && $enteredAt >= $this->queuedAt
            ? ($enteredAt - $this->queuedAt) * 1000
            : null;
        $execution = [
            'profile' => $assessment->execution_profile,
            'feedback_schedule' => $assessment->feedback_schedule,
            'pipeline_version' => null,
            'attempt' => $attempt,
            'timing' => [
                'queue_ms' => $queueMs, 'decode_ms' => null, 'scoring_ms' => null,
                'collect_errors_ms' => null, 'ipa_ms' => null, 'feedback_ms' => null,
                'service_ms' => null, 'job_ms' => null,
            ],
            'ipa' => ['lookup_count' => null, 'max_concurrency' => null],
        ];

        // Android sẽ thấy trạng thái processing trong lần polling tiếp theo.
        $assessment->update([
            'status' => SpeakingAssessment::STATUS_PROCESSING,
            'error_code' => null,
            'execution_metrics' => $execution,
        ]);

        // PronunciationScorer được container Laravel bind tới OpenPronounce hoặc SpeechAce.
        try {
            $payload = $client->score($assessment);
        } catch (Throwable $exception) {
            $execution['timing']['job_ms'] = (hrtime(true) - $started) / 1_000_000;
            $assessment->update(['execution_metrics' => $execution]);
            throw $exception;
        }

        $service = $payload['execution'] ?? [];
        $execution['pipeline_version'] = $service['pipeline_version'] ?? null;
        $execution['spans'] = $service['spans'] ?? null;
        foreach (['decode_ms', 'scoring_ms', 'collect_errors_ms', 'ipa_ms', 'feedback_ms', 'service_ms'] as $key) {
            $execution['timing'][$key] = $service['timing'][$key] ?? null;
        }
        $execution['ipa'] = [
            'lookup_count' => $service['ipa']['lookup_count'] ?? null,
            'max_concurrency' => $service['ipa']['max_concurrency'] ?? null,
        ];
        $execution['timing']['job_ms'] = (hrtime(true) - $started) / 1_000_000;
        $textScore = $payload['text_score'];

        $assessment->update([
            'status' => SpeakingAssessment::STATUS_COMPLETED,
            'execution_metrics' => $execution,
            'transcript' => $textScore['text'] ?? null,
            'result' => [
                'text_score' => $textScore,
                'speechace_score' => $textScore['speechace_score'] ?? null,
                'ielts_score' => $textScore['ielts_score'] ?? null,
                'pte_score' => $textScore['pte_score'] ?? null,
                'cefr_score' => $textScore['cefr_score'] ?? null,
                'provider_version' => $payload['version'] ?? null,
                'provider' => $payload['provider'] ?? 'speechace',
            ],
            'processed_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        // failed() chỉ chạy sau khi queue đã dùng hết số lần thử được cấu hình.
        SpeakingAssessment::query()
            ->whereKey($this->assessmentId)
            ->whereNotIn('status', [SpeakingAssessment::STATUS_COMPLETED])
            ->update([
                'status' => SpeakingAssessment::STATUS_FAILED,
                'error_code' => 'PRONUNCIATION_SCORING_FAILED',
                'processed_at' => now(),
            ]);
    }
}
