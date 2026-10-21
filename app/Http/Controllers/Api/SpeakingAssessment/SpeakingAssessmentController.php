<?php

namespace App\Http\Controllers\Api\SpeakingAssessment;

use App\Http\Controllers\Controller;
use App\Http\Requests\SpeakingAssessment\StoreSpeakingAssessmentRequest;
use App\Http\Resources\SpeakingAssessmentResource;
use App\Jobs\ScoreSpeakingAssessment;
use App\Models\SpeakingAssessment\PronunciationSentence;
use App\Models\SpeakingAssessment\SpeakingAssessment;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SpeakingAssessmentController extends Controller
{
    /**
     * Nhận audio từ Android, lưu request ở trạng thái queued và trả HTTP 202.
     * Việc gọi model AI được giao cho ScoreSpeakingAssessment để request không bị treo lâu.
     */
    public function store(StoreSpeakingAssessmentRequest $request): JsonResponse
    {
        $provider = config('services.speaking_assessment.provider');
        $configured = $provider === 'openpronounce'
            ? (bool) config('services.openpronounce.url')
            : (bool) config('services.speechace.api_key');

        if (! $configured) {
            return response()->json([
                'status_code' => Response::HTTP_SERVICE_UNAVAILABLE,
                'message' => 'Speech assessment is not configured.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        // Khi có sentence_id, luôn tin nội dung trong database thay vì text do client gửi lên.
        $sentenceId = $request->validated('sentence_id');
        $sentence = $sentenceId
            ? PronunciationSentence::query()->where('is_active', true)->findOrFail($sentenceId)
            : null;
        $referenceText = $sentence?->text ?? trim((string) $request->validated('reference_text'));
        $dialect = $sentence?->dialect ?? $request->validated('dialect');

        $audio = $request->file('audio');
        $idempotencyKey = $request->validated('idempotency_key');
        $audioHash = hash_file('sha256', $audio->getRealPath());
        $requestHash = hash('sha256', implode('|', [
            $sentence?->id ?? 'custom',
            $referenceText,
            $dialect,
            $audioHash,
        ]));

        // Cùng idempotency_key và cùng nội dung sẽ trả lại bản ghi cũ, không tạo job trùng.
        $existing = SpeakingAssessment::query()
            ->where('user_id', $request->user()->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $this->respondToDuplicate($existing, $requestHash);
        }

        $uuid = (string) Str::uuid();
        $disk = config('services.speechace.storage_disk');
        $extension = strtolower($audio->getClientOriginalExtension());
        $path = $audio->storeAs(
            'speaking-assessments/'.$request->user()->id,
            $uuid.'.'.$extension,
            $disk
        );

        if (! $path) {
            return response()->json([
                'status_code' => Response::HTTP_INTERNAL_SERVER_ERROR,
                'message' => 'The audio could not be stored.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            $assessment = DB::transaction(function () use ($request, $uuid, $path, $idempotencyKey, $requestHash, $sentence, $referenceText, $dialect) {
                return SpeakingAssessment::query()->create([
                    'uuid' => $uuid,
                    'user_id' => $request->user()->id,
                    'pronunciation_sentence_id' => $sentence?->id,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'reference_text' => $referenceText,
                    'dialect' => $dialect,
                    'status' => SpeakingAssessment::STATUS_QUEUED,
                    'audio_path' => $path,
                ]);
            });
        } catch (QueryException $exception) {
            Storage::disk($disk)->delete($path);

            $existing = SpeakingAssessment::query()
                ->where('user_id', $request->user()->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $this->respondToDuplicate($existing, $requestHash);
            }

            throw $exception;
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }

        // Chỉ dispatch sau khi transaction đã commit để worker luôn đọc được assessment.
        ScoreSpeakingAssessment::dispatch($assessment->id)->afterCommit();

        return response()->json([
            'status_code' => Response::HTTP_ACCEPTED,
            'message' => 'Speaking assessment queued.',
            'data' => new SpeakingAssessmentResource($assessment),
        ], Response::HTTP_ACCEPTED);
    }

    private function respondToDuplicate(SpeakingAssessment $assessment, string $requestHash): JsonResponse
    {
        if (! hash_equals($assessment->request_hash, $requestHash)) {
            return response()->json([
                'status_code' => Response::HTTP_CONFLICT,
                'message' => 'Idempotency key was already used with a different request.',
            ], Response::HTTP_CONFLICT);
        }

        return response()->json([
            'status_code' => Response::HTTP_ACCEPTED,
            'message' => 'Speaking assessment already exists.',
            'data' => new SpeakingAssessmentResource($assessment),
        ], Response::HTTP_ACCEPTED);
    }

    public function show(string $uuid): JsonResponse
    {
        // Android polling endpoint này cho đến khi status là completed hoặc failed.
        $assessment = SpeakingAssessment::query()
            ->where('uuid', $uuid)
            ->where('user_id', request()->user()->id)
            ->first();

        if (! $assessment) {
            return response()->json([
                'status_code' => Response::HTTP_NOT_FOUND,
                'message' => 'Speaking assessment not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status_code' => Response::HTTP_OK,
            'message' => 'Speaking assessment retrieved.',
            'data' => new SpeakingAssessmentResource($assessment),
        ], Response::HTTP_OK);
    }

    public function audio(string $uuid): StreamedResponse|JsonResponse
    {
        $assessment = SpeakingAssessment::query()
            ->where('uuid', $uuid)
            ->where('user_id', request()->user()->id)
            ->first();

        $disk = config('services.speechace.storage_disk');

        if (! $assessment || ! Storage::disk($disk)->exists($assessment->audio_path)) {
            return response()->json([
                'status_code' => Response::HTTP_NOT_FOUND,
                'message' => 'Speaking assessment audio not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        return Storage::disk($disk)->download(
            $assessment->audio_path,
            basename($assessment->audio_path)
        );
    }

    public function destroy(string $uuid): JsonResponse
    {
        $assessment = SpeakingAssessment::query()
            ->where('uuid', $uuid)
            ->where('user_id', request()->user()->id)
            ->first();

        if (! $assessment) {
            return response()->json([
                'status_code' => Response::HTTP_NOT_FOUND,
                'message' => 'Speaking assessment not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        Storage::disk(config('services.speechace.storage_disk'))->delete($assessment->audio_path);
        $assessment->delete();

        return response()->json([
            'status_code' => Response::HTTP_OK,
            'message' => 'Speaking assessment deleted.',
        ]);
    }
}
