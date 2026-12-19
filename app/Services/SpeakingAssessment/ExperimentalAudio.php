<?php

namespace App\Services\SpeakingAssessment;

use Illuminate\Http\UploadedFile;
use SplFileObject;

/** The demo accepts only our canonical WAV and Android MediaMuxer audio files. */
class ExperimentalAudio
{
    private const RATE = 44100;

    private const MAX_SECONDS = 60;

    public function matches(UploadedFile $audio, string $profile): bool
    {
        $extension = strtolower($audio->getClientOriginalExtension());
        $file = $audio->openFile('rb');

        return match ($profile) {
            'server_pcm_v1' => $extension === 'wav' && $this->pcm($file),
            'local_aac_v1' => $extension === 'm4a' && $this->aac($file),
            default => false,
        };
    }

    private function pcm(SplFileObject $file): bool
    {
        $bytes = $file->getSize() - 44;
        if ($bytes <= 0 || $bytes % 2 !== 0 || $bytes > self::MAX_SECONDS * self::RATE * 2) {
            return false;
        }
        $header = 'RIFF'.pack('V', 36 + $bytes).'WAVEfmt '
            .pack('VvvVVvv', 16, 1, 1, self::RATE, self::RATE * 2, 2, 16)
            .'data'.pack('V', $bytes);

        return $file->fread(44) === $header;
    }

    private function aac(SplFileObject $file): bool
    {
        $root = [0, $file->getSize()];
        $type = $this->box($file, $root, 'ftyp');
        if (! $type || $type[0] !== 8 || ! $this->box($file, $root, 'mdat')) {
            return false;
        }

        $parent = $root;
        foreach (['moov', 'trak', 'mdia', 'minf', 'stbl', 'stsd', 'mp4a', 'esds'] as $name) {
            $parent = $this->box($file, $parent, $name);
            if (! $parent) {
                return false;
            }
            [$start, $end] = $parent;
            if ($name === 'mdia' && ! $this->validDuration($file, $parent)) {
                return false;
            }
            if ($name === 'stsd') {
                $parent[0] += 8; // version, flags and entry count
            }
            if ($name === 'mp4a') {
                if ($end - $start < 28) {
                    return false;
                }
                $file->fseek($start + 16);
                if ($file->fread(2) !== pack('n', 1) || $file->fseek($start + 24) !== 0
                    || $file->fread(4) !== pack('nn', self::RATE, 0)) {
                    return false;
                }
                $parent[0] += 28;
            }
        }

        // AAC-LC, 44.1 kHz, mono AudioSpecificConfig inside the ES descriptor.
        $file->fseek($start);

        $descriptor = $file->fread(min($end - $start, 512));

        return preg_match('/\x05\x80{0,3}[\x02-\x7f]\x12\x08/', $descriptor) === 1;
    }

    private function validDuration(SplFileObject $file, array $media): bool
    {
        $header = $this->box($file, $media, 'mdhd');
        if (! $header || $header[1] - $header[0] < 20) {
            return false;
        }
        $file->fseek($header[0]);
        $version = ord($file->fread(1));
        if ($version > 1 || ($version === 1 && $header[1] - $header[0] < 32)) {
            return false;
        }
        $file->fseek($header[0] + ($version ? 20 : 12));
        $scale = unpack('N', $file->fread(4))[1];
        $duration = unpack($version ? 'J' : 'N', $file->fread($version ? 8 : 4))[1];

        // One end-of-stream flush can add a few AAC frames.
        return $scale > 0 && $duration > 0 && $duration / $scale <= self::MAX_SECONDS + 0.1;
    }

    /** Return the payload bounds of an MP4 box, skipping audio bytes without reading them. */
    private function box(SplFileObject $file, array $parent, string $name): ?array
    {
        [$offset, $end] = $parent;
        for ($i = 0; $i < 64 && $offset + 8 <= $end; $i++) {
            $file->fseek($offset);
            $size = unpack('N', $file->fread(4))[1];
            $type = $file->fread(4);
            if ($size === 1 && $offset + 16 <= $end) {
                $size = unpack('J', $file->fread(8))[1];
            }
            if ($size < $file->ftell() - $offset || $size > $end - $offset) {
                return null;
            }
            $offset += $size;
            if ($type === $name && $file->ftell() < $offset) {
                return [$file->ftell(), $offset];
            }
        }

        return null;
    }
}
