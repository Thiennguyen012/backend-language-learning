<?php

namespace App\Console\Commands;

use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Models\SpeakingAssessment\SpeakingLevelAssessment;
use App\Services\SpeakingAssessment\AudioEncryptionService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * Xóa file ghi âm đã hết thời hạn lưu (cơ chế 6).
 * Chỉ xóa file audio; điểm số và nhận xét vẫn giữ để người dùng theo dõi tiến độ.
 */
class PruneSpeakingAudio extends Command
{
    protected $signature = 'speaking-audio:prune';

    protected $description = 'Delete speaking audio files whose retention period has expired';

    public function handle(AudioEncryptionService $audioStorage): int
    {
        $total = 0;

        foreach ([SpeakingAssessment::class, SpeakingLevelAssessment::class] as $modelClass) {
            $deleted = 0;

            $modelClass::query()
                ->whereNotNull('audio_path')
                ->whereNull('audio_deleted_at')
                ->where('audio_expires_at', '<=', now())
                // Không xóa audio đang chờ hoặc đang được chấm điểm.
                ->whereNotIn('status', [$modelClass::STATUS_QUEUED, $modelClass::STATUS_PROCESSING])
                ->chunkById(100, function ($assessments) use ($audioStorage, &$deleted) {
                    /** @var Model $assessment */
                    foreach ($assessments as $assessment) {
                        $audioStorage->delete($assessment->audio_path);
                        $assessment->forceFill(['audio_deleted_at' => now()])->save();
                        $deleted++;
                    }
                });

            $this->line(sprintf('  %-26s %d file', class_basename($modelClass), $deleted));
            $total += $deleted;
        }

        $this->info("Deleted {$total} expired speaking audio file(s).");

        return self::SUCCESS;
    }
}
