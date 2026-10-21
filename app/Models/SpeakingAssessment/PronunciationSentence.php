<?php

namespace App\Models\SpeakingAssessment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PronunciationSentence extends Model
{
    protected $fillable = [
        'text',
        'level',
        'dialect',
        'topic',
        'is_active',
        'usage_count',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'usage_count' => 'integer',
        ];
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(SpeakingAssessment::class);
    }
}
