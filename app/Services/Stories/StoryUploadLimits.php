<?php

declare(strict_types=1);

namespace App\Services\Stories;

use App\Models\StorySetting;

/** The limits a member can actually upload within: the configured story limits capped by the PHP runtime. */
final class StoryUploadLimits
{
    /** Room kept for the multipart envelope and the caption so a file at the limit still fits post_max_size. */
    public const POST_HEADROOM_BYTES = 64 * 1024;

    public function __construct(private readonly PhpUploadLimits $php) {}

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

    public function megabytes(int $bytes): string
    {
        $mb = $bytes / (1024 * 1024);

        return rtrim(rtrim(number_format($mb, $mb < 10 ? 1 : 0, '.', ''), '0'), '.').' MB';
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
