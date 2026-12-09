<?php

namespace App\Services\SpeakingAssessment;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Mã hóa file ghi âm khi lưu trữ (encryption at rest) bằng AES-256-GCM.
 *
 * Định dạng file trên disk: MAGIC (4 byte) ‖ IV (12 byte) ‖ ciphertext ‖ tag (16 byte).
 * Đường dẫn file được dùng làm AAD, nên không thể tráo file mã hóa giữa các bản ghi/người dùng.
 * Khóa lấy từ AUDIO_ENCRYPTION_KEY, tách riêng khỏi APP_KEY.
 */
class AudioEncryptionService
{
    public const ENCRYPTED_EXTENSION = '.enc';

    private const CIPHER = 'aes-256-gcm';

    private const MAGIC = 'EAU1';

    private const IV_LENGTH = 12;

    private const TAG_LENGTH = 16;

    private const MIME_TYPES = [
        'm4a' => 'audio/mp4',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'webm' => 'audio/webm',
        'ogg' => 'audio/ogg',
        'aiff' => 'audio/aiff',
    ];

    /**
     * Mã hóa file upload rồi ghi xuống disk; bản rõ không bao giờ được ghi ra ổ đĩa.
     */
    public function store(UploadedFile $audio, string $directory, string $name): string
    {
        $plain = file_get_contents($audio->getRealPath());

        if ($plain === false) {
            throw new RuntimeException('The uploaded audio could not be read.');
        }

        $extension = strtolower($audio->getClientOriginalExtension());
        $path = trim($directory, '/').'/'.$name.'.'.$extension.self::ENCRYPTED_EXTENSION;

        if (! $this->disk()->put($path, $this->encrypt($plain, $path))) {
            throw new RuntimeException('The audio could not be stored.');
        }

        return $path;
    }

    /**
     * Đọc và giải mã trong bộ nhớ. File cũ (lưu trước khi có mã hóa) được trả nguyên trạng.
     */
    public function read(string $path): string
    {
        $payload = $this->disk()->get($path);

        if (! is_string($payload) || $payload === '') {
            throw new RuntimeException('The audio file is unavailable.');
        }

        return $this->isEncrypted($payload) ? $this->decrypt($payload, $path) : $payload;
    }

    public function exists(?string $path): bool
    {
        return $path !== null && $path !== '' && $this->disk()->exists($path);
    }

    public function delete(?string $path): void
    {
        if ($path) {
            $this->disk()->delete($path);
        }
    }

    /**
     * Xóa toàn bộ audio của một người dùng (dùng khi xóa vĩnh viễn tài khoản).
     */
    public function deleteUserAudio(int $userId): void
    {
        $this->disk()->deleteDirectory('speaking-assessments/'.$userId);
        $this->disk()->deleteDirectory('speaking-level-assessments/'.$userId);
    }

    public function encrypt(string $plain, string $associatedData = ''): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $cipherText = openssl_encrypt(
            $plain,
            self::CIPHER,
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $associatedData,
            self::TAG_LENGTH
        );

        if ($cipherText === false) {
            throw new RuntimeException('Audio encryption failed.');
        }

        return self::MAGIC.$iv.$cipherText.$tag;
    }

    public function decrypt(string $payload, string $associatedData = ''): string
    {
        $headerLength = strlen(self::MAGIC);

        if (! $this->isEncrypted($payload) || strlen($payload) < $headerLength + self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Audio payload is not in the encrypted format.');
        }

        $iv = substr($payload, $headerLength, self::IV_LENGTH);
        $tag = substr($payload, -self::TAG_LENGTH);
        $cipherText = substr($payload, $headerLength + self::IV_LENGTH, -self::TAG_LENGTH);

        $plain = openssl_decrypt(
            $cipherText,
            self::CIPHER,
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $associatedData
        );

        // GCM trả false khi tag không khớp: file bị sửa, bị tráo, hoặc sai khóa.
        if ($plain === false) {
            throw new RuntimeException('Audio integrity check failed.');
        }

        return $plain;
    }

    public function isEncrypted(string $payload): bool
    {
        return str_starts_with($payload, self::MAGIC);
    }

    /**
     * Tên file gốc (bỏ đuôi .enc) để gửi cho dịch vụ chấm điểm hoặc trả về khi tải.
     */
    public function originalName(string $path): string
    {
        $name = basename($path);

        return str_ends_with($name, self::ENCRYPTED_EXTENSION)
            ? substr($name, 0, -strlen(self::ENCRYPTED_EXTENSION))
            : $name;
    }

    public function mimeType(string $path): string
    {
        $extension = strtolower(pathinfo($this->originalName($path), PATHINFO_EXTENSION));

        return self::MIME_TYPES[$extension] ?? 'application/octet-stream';
    }

    private function key(): string
    {
        $key = (string) config('services.speaking_audio.encryption_key');

        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        if (strlen($key) !== 32) {
            throw new RuntimeException('AUDIO_ENCRYPTION_KEY must be a 32-byte key, e.g. base64:<44 chars>.');
        }

        return $key;
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('services.speaking_assessment.storage_disk'));
    }
}
