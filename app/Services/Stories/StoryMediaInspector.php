<?php

declare(strict_types=1);

namespace App\Services\Stories;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class StoryMediaInspector
{
    public function inspect(UploadedFile $file, int $maxVideoDurationSeconds): ?float
    {
        $mime = $file->getMimeType();
        if (is_string($mime) && str_starts_with($mime, 'image/')) {
            $image = @getimagesize($file->getPathname());
            if ($image === false || ! in_array($image[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                throw ValidationException::withMessages(['media' => __('errors.stories.image_invalid')]);
            }

            return null;
        }

        return $this->inspectVideoFile($file->getPathname(), (string) $mime, $maxVideoDurationSeconds);
    }

    /** Probe a local video file of a sniffed mime type; returns its duration in seconds or rejects with a 422. */
    public function inspectVideoFile(string $path, string $mime, int $maxVideoDurationSeconds): float
    {
        $binary = config('stories.ffprobe_binary') ?: (new ExecutableFinder)->find('ffprobe');
        if (! is_string($binary) || $binary === '') {
            throw ValidationException::withMessages(['media' => __('errors.stories.video_validation_unavailable')]);
        }

        // Pin the demuxer to the container the file was sniffed as, so ffprobe never auto-detects (and parses) an
        // unexpected format such as a playlist or concat script, and never opens anything but a local file.
        $demuxer = match ($mime) {
            'video/mp4' => 'mov,mp4,m4a,3gp,3g2,mj2',
            'video/webm' => 'matroska,webm',
            default => throw ValidationException::withMessages(['media' => __('errors.stories.video_format_unsupported')]),
        };

        $process = new Process([
            $binary,
            '-v', 'error',
            '-protocol_whitelist', 'file',
            '-f', $demuxer,
            '-probesize', '10000000',
            '-analyzeduration', '10000000',
            '-show_entries', 'format=duration:stream=codec_type',
            '-of', 'json',
            $path,
        ]);
        $process->setTimeout(8);
        try {
            $process->run();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['media' => __('errors.stories.video_not_inspectable')]);
        }
        if (! $process->isSuccessful()) {
            throw ValidationException::withMessages(['media' => __('errors.stories.video_corrupt')]);
        }

        $metadata = json_decode($process->getOutput(), true);
        $duration = is_array($metadata) ? (float) ($metadata['format']['duration'] ?? 0) : 0.0;
        $hasVideo = collect($metadata['streams'] ?? [])->contains(static fn ($stream): bool => ($stream['codec_type'] ?? null) === 'video');
        if (! $hasVideo || $duration <= 0 || $duration > $maxVideoDurationSeconds) {
            throw ValidationException::withMessages(['media' => __('errors.stories.video_too_long', ['seconds' => $maxVideoDurationSeconds])]);
        }

        return $duration;
    }
}
