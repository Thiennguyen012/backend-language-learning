<?php

namespace App\Models\SpeakingAssessment;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SpeakingAssessment extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'uuid',
        'user_id',
        'pronunciation_sentence_id',
        'idempotency_key',
        'request_hash',
        'execution_profile',
        'feedback_schedule',
        'experiment_id',
        'execution_metrics',
        'reference_text',
        'dialect',
        'status',
        'audio_path',
        'audio_expires_at',
        'audio_deleted_at',
        'transcript',
        'result',
        'error_code',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'execution_metrics' => 'array',
            'processed_at' => 'datetime',
            'audio_expires_at' => 'datetime',
            'audio_deleted_at' => 'datetime',
        ];
    }

    public function sentence(): BelongsTo
    {
        return $this->belongsTo(PronunciationSentence::class, 'pronunciation_sentence_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
