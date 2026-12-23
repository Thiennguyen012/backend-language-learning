<?php

namespace App\Http\Requests\SpeakingAssessment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSpeakingAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sentence_id' => [
                'nullable',
                'integer',
                Rule::exists('pronunciation_sentences', 'id')->where('is_active', true),
            ],
            'reference_text' => ['nullable', 'required_without:sentence_id', 'string', 'max:3000'],
            'dialect' => [
                'nullable',
                'required_without:sentence_id',
                'string',
                'in:en-us,en-gb,fr-fr,fr-ca,es-es,es-mx',
            ],
            'idempotency_key' => ['required', 'uuid'],
            // Android's AAC-in-MP4 recordings are commonly identified by PHP as
            // audio/mp4 or application/octet-stream, so Laravel's content-based
            // `mimes` rule rejects valid .m4a uploads. Validate the uploaded file,
            // its allowed client extension, and size instead.
            'audio' => ['required', 'file', 'extensions:wav,mp3,m4a,webm,ogg,aiff', 'max:10240'],
        ];
    }
}
