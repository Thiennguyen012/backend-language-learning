<?php

namespace App\Http\Controllers\Api\SpeakingAssessment;

use App\Http\Controllers\Controller;
use App\Http\Requests\SpeakingAssessment\RandomPronunciationSentenceRequest;
use App\Http\Resources\PronunciationSentenceResource;
use App\Models\SpeakingAssessment\PronunciationSentence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class PronunciationSentenceController extends Controller
{
    /** Trả một câu đang hoạt động theo dialect/level và cố tránh lặp câu hiện tại. */
    public function random(RandomPronunciationSentenceRequest $request): JsonResponse
    {
        $levels = $request->validated('levels', ['A2', 'B1']);
        $dialect = $request->validated('dialect', 'en-us');
        $excludeId = $request->validated('exclude_id');

        $query = fn (): Builder => PronunciationSentence::query()
            ->where('is_active', true)
            ->where('dialect', $dialect)
            ->whereIn('level', $levels);

        $sentence = $query()
            ->when($excludeId, fn (Builder $builder) => $builder->whereKeyNot($excludeId))
            ->inRandomOrder()
            ->first();

        // If the filters only contain the excluded sentence, return it rather than
        // failing. The client still avoids repeats whenever another option exists.
        $sentence ??= $query()->inRandomOrder()->first();

        if (! $sentence) {
            return response()->json([
                'status_code' => Response::HTTP_NOT_FOUND,
                'message' => 'No active pronunciation sentence matches the requested filters.',
            ], Response::HTTP_NOT_FOUND);
        }

        // Chỉ dùng để theo dõi mức sử dụng, không tác động tới điểm của người học.
        $sentence->increment('usage_count');

        return response()->json([
            'status_code' => Response::HTTP_OK,
            'message' => 'Pronunciation sentence retrieved.',
            'data' => new PronunciationSentenceResource($sentence),
        ]);
    }
}
