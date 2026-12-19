<?php

namespace App\Http\Requests\SpeakingAssessment;

use App\Services\SpeakingAssessment\ExperimentalAudio;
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
        $experimentsEnabled = config('services.speaking_assessment.experiments')
            && config('services.speaking_assessment.provider') === 'openpronounce'
            && app()->environment(['local', 'testing']);

        $profiles = $experimentsEnabled ? ['legacy', 'server_pcm_v1', 'local_aac_v1'] : ['legacy'];
        $schedules = $experimentsEnabled ? ['serial', 'parallel2'] : ['serial'];

        return [
            'execution_profile' => ['sometimes', 'required', Rule::in($profiles)],
            'feedback_schedule' => ['sometimes', 'required', Rule::in($schedules)],
            'experiment_id' => [Rule::prohibitedIf(! $experimentsEnabled), 'sometimes', 'required', 'alpha_dash:ascii', 'max:64'],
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
            'audio' => [
                'bail', 'required', 'file', 'extensions:wav,mp3,m4a,webm,ogg,aiff', 'max:10240',
                function ($attribute, $file, $fail) use ($profiles) {
                    $profile = $this->input('execution_profile', 'legacy');
                    if ($profile !== 'legacy' && in_array($profile, $profiles, true)
                        && ! app(ExperimentalAudio::class)->matches($file, $profile)) {
                        $fail('Định dạng âm thanh không khớp với chế độ đã chọn.');
                    }
                },
            ],
        ];
    }
}
