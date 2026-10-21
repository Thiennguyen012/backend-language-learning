<?php

namespace App\Http\Requests\SpeakingAssessment;

use Illuminate\Foundation\Http\FormRequest;

class RandomPronunciationSentenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'exclude_id' => ['nullable', 'integer'],
            'dialect' => ['nullable', 'string', 'in:en-us,en-gb'],
            'levels' => ['nullable', 'array'],
            'levels.*' => ['string', 'in:A2,B1'],
        ];
    }
}
