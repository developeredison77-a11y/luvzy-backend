<?php

declare(strict_types=1);

namespace App\Services\Stories;

use App\Models\StorySetting;
use App\Services\Media\ImageFormatSupport;

/** The limits a member can actually upload within: the configured story limits capped by the PHP runtime. */
final class StoryUploadLimits
{
    /** Room kept for the multipart envelope and the caption so a file at the limit still fits post_max_size. */
    public const POST_HEADROOM_BYTES = 64 * 1024;

    public function __construct(private readonly PhpUploadLimits $php, private readonly ImageFormatSupport $formats) {}

    public function maxImageBytes(?StorySetting $settings = null): int
    {
        return $this->effective(($settings ?? StorySetting::current())->max_image_size_kb);
    }

    public function maxVideoBytes(?StorySetting $settings = null): int
    {
        return $this->effective(($settings ?? StorySetting::current())->max_video_size_kb);
    }

    /** @return array{max_image_bytes: int, max_video_bytes: int, max_video_seconds: int} */
    public function forMembers(?StorySetting $settings = null): array
    {
        $settings ??= StorySetting::current();

        return [
            'max_image_bytes' => $this->maxImageBytes($settings),
            'max_video_bytes' => $this->maxVideoBytes($settings),
            'max_video_seconds' => (int) $settings->max_video_duration_seconds,
        ];
    }

    /**
     * The one upload policy published to every client (stories and profile photos): the effective size limits and
     * the accepted types. HEIC/HEIF are listed only when this server can decode them.
     *
     * @return array{max_image_bytes: int, max_video_bytes: int, max_video_seconds: int, image_types: list<string>, image_extensions: list<string>, video_types: list<string>, video_extensions: list<string>}
     */
    public function uploadLimits(?StorySetting $settings = null): array
    {
        return [
            ...$this->forMembers($settings),
            'image_types' => $this->imageMimeTypes(),
            'image_extensions' => $this->imageExtensions(),
            'video_types' => $this->videoMimeTypes(),
            'video_extensions' => $this->videoExtensions(),
        ];
    }

    /** @return list<string> */
    public function imageMimeTypes(): array
    {
        return ['image/jpeg', 'image/png', 'image/webp', 'image/gif', ...($this->formats->heicSupported() ? ['image/heic', 'image/heif'] : [])];
    }

    /** @return list<string> */
    public function imageExtensions(): array
    {
        return ['jpg', 'jpeg', 'png', 'webp', 'gif', ...($this->formats->heicSupported() ? ['heic', 'heif'] : [])];
    }

    /** @return list<string> */
    public function videoMimeTypes(): array
    {
        return ['video/mp4', 'video/webm'];
    }

    /** @return list<string> */
    public function videoExtensions(): array
    {
        return ['mp4', 'webm'];
    }

    public function megabytes(int $bytes): string
    {
        $mb = $bytes / (1024 * 1024);

        $text = number_format($mb, $mb < 10 ? 1 : 0, '.', '');

        // Only a decimal part may lose trailing zeros: "10" and "40" must stay as they are.
        return (str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text).' MB';
    }

    private function effective(int $configuredKb): int
    {
        $limit = max(1, $configuredKb) * 1024;
        if (($file = $this->php->uploadMaxFilesizeBytes()) !== null) {
            $limit = min($limit, $file);
        }
        if (($post = $this->php->postMaxSizeBytes()) !== null) {
            $limit = min($limit, max(1024, $post - self::POST_HEADROOM_BYTES));
        }

        return $limit;
    }
}
