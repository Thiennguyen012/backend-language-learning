<?php

namespace App\Http\Controllers\Api\SpeakingAssessment;

use App\Http\Controllers\Controller;
use App\Http\Requests\SpeakingAssessment\StoreSpeakingAssessmentRequest;
use App\Http\Resources\SpeakingAssessmentResource;
use App\Jobs\ScoreSpeakingAssessment;
use App\Models\SpeakingAssessment\PronunciationSentence;
use App\Models\SpeakingAssessment\SpeakingAssessment;
use App\Services\SpeakingAssessment\AudioEncryptionService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SpeakingAssessmentController extends Controller
{
    public function __construct(private AudioEncryptionService $audioStorage) {}

    /**
     * Nhận audio từ Android, lưu request ở trạng thái queued và trả HTTP 202.
     * Việc gọi model AI được giao cho ScoreSpeakingAssessment để request không bị treo lâu.
     */
    public function store(StoreSpeakingAssessmentRequest $request): JsonResponse
    {
        $provider = config('services.speaking_assessment.provider');
        $configured = match ($provider) {
            'openpronounce' => (bool) config('services.openpronounce.url'),
            // Bộ chấm mô phỏng chỉ hợp lệ trên môi trường đo cục bộ.
            'fixture' => app()->environment(['local', 'testing']),
            default => (bool) config('services.speechace.api_key'),
        };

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
        $profile = $request->validated('execution_profile', 'legacy');
        $schedule = $request->validated('feedback_schedule', 'serial');
        $experiment = $request->validated('experiment_id');
        $identity = [
            $sentence?->id ?? 'custom',
            $referenceText,
            $dialect,
            $audioHash,
        ];
        // Preserve replay of requests hashed before the execution fields existed.
        if ($profile !== 'legacy' || $schedule !== 'serial' || $experiment !== null) {
            array_push($identity, $profile, $schedule, $experiment ?? '');
        }
        $requestHash = hash('sha256', implode('|', $identity));

        // Cùng idempotency_key và cùng nội dung sẽ trả lại bản ghi cũ, không tạo job trùng.
        $existing = SpeakingAssessment::query()
            ->where('user_id', $request->user()->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $this->respondToDuplicate($existing, $requestHash);
        }

        $uuid = (string) Str::uuid();
        // Audio được mã hóa AES-256-GCM trước khi ghi xuống disk (cơ chế 6).
        $path = $this->audioStorage->store($audio, 'speaking-assessments/'.$request->user()->id, $uuid);

        try {
            $assessment = DB::transaction(function () use ($request, $uuid, $path, $idempotencyKey, $requestHash, $sentence, $referenceText, $dialect, $profile, $schedule, $experiment) {
                return SpeakingAssessment::query()->create([
                    'uuid' => $uuid,
                    'user_id' => $request->user()->id,
                    'pronunciation_sentence_id' => $sentence?->id,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'execution_profile' => $profile,
                    'feedback_schedule' => $schedule,
                    'experiment_id' => $experiment,
                    'reference_text' => $referenceText,
                    'dialect' => $dialect,
                    'status' => SpeakingAssessment::STATUS_QUEUED,
                    'audio_path' => $path,
                    'audio_expires_at' => now()->addDays(config('services.speaking_audio.retention_days')),
                ]);
            });
        } catch (QueryException $exception) {
            $this->audioStorage->delete($path);

            $existing = SpeakingAssessment::query()
                ->where('user_id', $request->user()->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $this->respondToDuplicate($existing, $requestHash);
            }

            throw $exception;
        } catch (\Throwable $exception) {
            $this->audioStorage->delete($path);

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

        // Header này cho middleware quota biết đây là request gửi lại, không tính thêm lượt.
        return response()->json([
            'status_code' => Response::HTTP_ACCEPTED,
            'message' => 'Speaking assessment already exists.',
            'data' => new SpeakingAssessmentResource($assessment),
        ], Response::HTTP_ACCEPTED, ['X-Idempotent-Replay' => 'true']);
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

    public function audio(string $uuid): Response|JsonResponse
    {
        $assessment = SpeakingAssessment::query()
            ->where('uuid', $uuid)
            ->where('user_id', request()->user()->id)
            ->first();

        if ($assessment?->audio_deleted_at) {
            return response()->json([
                'status_code' => Response::HTTP_GONE,
                'message' => 'Speaking assessment audio has expired and was deleted.',
            ], Response::HTTP_GONE);
        }

        if (! $assessment || ! $this->audioStorage->exists($assessment->audio_path)) {
            return response()->json([
                'status_code' => Response::HTTP_NOT_FOUND,
                'message' => 'Speaking assessment audio not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        // Giải mã trong bộ nhớ và trả cho chủ sở hữu; file trên disk vẫn luôn là bản mã.
        $name = $this->audioStorage->originalName($assessment->audio_path);

        return response($this->audioStorage->read($assessment->audio_path), Response::HTTP_OK, [
            'Content-Type' => $this->audioStorage->mimeType($assessment->audio_path),
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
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

        $this->audioStorage->delete($assessment->audio_path);
        $assessment->delete();

        return response()->json([
            'status_code' => Response::HTTP_OK,
            'message' => 'Speaking assessment deleted.',
        ]);
    }
}
