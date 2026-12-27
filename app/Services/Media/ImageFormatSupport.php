<?php

declare(strict_types=1);

namespace App\Services\Media;

/**
 * What image formats this server can really read and re-encode. JPEG, PNG, WebP and GIF come from the PHP image
 * functions; HEIC/HEIF additionally needs Imagick built with a HEIC delegate. Kept non-final so tests can
 * substitute fixed answers instead of depending on the machine's extensions.
 */
class ImageFormatSupport
{
    private static ?bool $heic = null;

    public function heicSupported(): bool
    {
        return self::$heic ??= extension_loaded('imagick') && \Imagick::queryFormats('HEIC') !== [];
    }

    /**
     * The sniffed content type of an image file, never its name or declared mime.
     *
     * @return 'jpeg'|'png'|'webp'|'gif'|'heic'|null
     */
    public function detect(string $path): ?string
    {
        $type = @getimagesize($path)[2] ?? null;
        $known = match (true) {
            $type === IMAGETYPE_JPEG => 'jpeg',
            $type === IMAGETYPE_PNG => 'png',
            $type === IMAGETYPE_WEBP => 'webp',
            $type === IMAGETYPE_GIF => 'gif',
            defined('IMAGETYPE_HEIF') && $type === constant('IMAGETYPE_HEIF') => 'heic',
            default => null,
        };
        if ($known !== null) {
            return $known === 'heic' && ! $this->heicSupported() ? null : $known;
        }
        if (! $this->heicSupported() || ! class_exists(\finfo::class)) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return in_array($mime, ['image/heic', 'image/heif'], true) ? 'heic' : null;
    }

    /** @return array{int, int}|null width and height of the first frame; null when it cannot be read. */
    public function dimensions(string $path): ?array
    {
        $size = @getimagesize($path);
        if ($size !== false && ($size[0] ?? 0) > 0 && ($size[1] ?? 0) > 0) {
            return [(int) $size[0], (int) $size[1]];
        }
        // Imagick is only used for HEIC, through an explicit coder: other formats are never auto-detected by it.
        if ($this->detect($path) !== 'heic' || ! extension_loaded('imagick')) {
            return null;
        }
        self::applyImagickLimits();
        $image = new \Imagick;
        try {
            $image->pingImage('heic:'.$path.'[0]');

            return [$image->getImageWidth(), $image->getImageHeight()];
        } catch (\Throwable) {
            return null;
        } finally {
            $image->clear();
        }
    }

    /** Caps what ImageMagick may allocate or decode, so a crafted file fails instead of exhausting the server. */
    public static function applyImagickLimits(): void
    {
        static $applied = false;
        if ($applied || ! extension_loaded('imagick')) {
            return;
        }
        $applied = true;
        $mib = 1024 * 1024;
        $limits = [
            'RESOURCETYPE_MEMORY' => 256 * $mib,
            'RESOURCETYPE_MAP' => 512 * $mib,
            'RESOURCETYPE_DISK' => 512 * $mib,
            'RESOURCETYPE_AREA' => 128_000_000,
            'RESOURCETYPE_WIDTH' => 16384,
            'RESOURCETYPE_HEIGHT' => 16384,
            'RESOURCETYPE_LISTLENGTH' => 300,
        ];
        foreach ($limits as $name => $value) {
            $constant = '\Imagick::'.$name;
            if (defined($constant)) {
                try {
                    \Imagick::setResourceLimit(constant($constant), $value);
                } catch (\Throwable) {
                    // A build that rejects one limit keeps the others.
                }
            }
        }
    }
}
