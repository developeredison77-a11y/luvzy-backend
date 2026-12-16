<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Small WebP copies of member photos (`?size=card` / `?size=thumb`) so lists do not decode 1024x1536 originals.
 *
 * - Whitelisted variants only; the variant file path is derived from the stored original path (a hash of it), never from
 *   request input, so there is nothing to traverse.
 * - Generated lazily on first request into a temp file that is renamed into place, so a half-written file is never served.
 * - An original already no wider than the variant's width is not copied: the original is served as is (no variant file).
 * - Any failure (unsupported or corrupt image, GD without WebP, memory, oversized pixel count) logs a warning
 *   per photo and the caller falls back to the original.
 */
final class MemberPhotoVariants
{
    /** variant => maximum width in pixels (height follows the aspect ratio; never upscaled) */
    public const WIDTHS = ['card' => 480, 'thumb' => 240];

    public const QUALITY = 80;

    /** Refuse to decode anything bigger than this many pixels (uploads are capped at 4096x4096 = 16.8M). */
    public const MAX_PIXELS = 25_000_000;

    public const EXISTS = 'exists';

    public const CREATED = 'created';

    /** No variant file: the original is already small enough. */
    public const ORIGINAL = 'original';

    public const FAILED = 'failed';

    private const FAILURE_TTL_SECONDS = 3600;

    /** The whitelisted variant name for a raw `size` query value, or null (serve the original). */
    public static function normalize(mixed $size): ?string
    {
        return is_string($size) && isset(self::WIDTHS[$size]) ? $size : null;
    }

    /** Storage path of [original]'s [variant]; a pure function of the stored path and the whitelisted name. */
    public static function pathFor(string $original, string $variant): string
    {
        $segments = explode('/', $original);
        $directory = ($segments[0] === 'user-profile-images' && count($segments) > 2)
            ? $segments[0].'/'.$segments[1]
            : (dirname($original) === '.' ? 'user-profile-images' : dirname($original));

        return $directory.'/variants/'.substr(hash('sha256', $original), 0, 24).'-'.$variant.'.webp';
    }

    /** Storage path of the variant file ready to serve, or null when the original must be served instead. */
    public static function ensure(string $original, string $variant): ?string
    {
        $status = self::build($original, $variant);

        return $status === self::EXISTS || $status === self::CREATED ? self::pathFor($original, $variant) : null;
    }

    /** Remove every variant of [original]; harmless when there are none. */
    public static function delete(?string $original): void
    {
        if ($original === null || $original === '') {
            return;
        }

        try {
            Storage::disk('local')->delete(array_map(fn (string $variant): string => self::pathFor($original, $variant), array_keys(self::WIDTHS)));
        } catch (Throwable) {
            // A variant that cannot be removed is only wasted disk; it is never served without its original.
        }
    }

    /**
     * Create [variant] of [original] when it is missing.
     *
     * A failure marker is written before the image is decoded and cleared only on success, so even a fatal error (out of
     * memory is not a Throwable) stops further attempts for an hour. A non-blocking lock keeps concurrent requests from
     * decoding the same photo; a request that does not get it serves the original.
     *
     * @return self::EXISTS|self::CREATED|self::ORIGINAL|self::FAILED
     */
    public static function build(string $original, string $variant, bool $force = false): string
    {
        $maxWidth = self::WIDTHS[$variant] ?? null;
        if ($maxWidth === null) {
            return self::FAILED;
        }

        $disk = Storage::disk('local');
        $target = self::pathFor($original, $variant);
        $hash = substr(hash('sha256', $original), 0, 24);
        $failureKey = 'member-photo-variant-failed:'.$hash.':'.$variant;
        $smallKey = 'member-photo-variant-small:'.$hash.':'.$variant;
        $lock = null;
        $temp = null;
        $source = null;
        $canvas = null;
        $restoreMemory = null;

        try {
            if (! $force && $disk->exists($target)) {
                return self::EXISTS;
            }
            // Stored paths are immutable random names, so "already small" holds for as long as the path does.
            if (! $force && Cache::has($smallKey)) {
                return self::ORIGINAL;
            }
            if (! $force && Cache::has($failureKey)) {
                return self::FAILED;
            }

            $lock = Cache::lock('member-photo-variant:'.$hash.':'.$variant, 30);
            if (! $lock->get()) {
                $lock = null;

                return self::FAILED;
            }
            if (! $force && $disk->exists($target)) {
                return self::EXISTS;
            }
            if (! $disk->exists($original)) {
                return self::FAILED;
            }

            Cache::put($failureKey, 1, self::FAILURE_TTL_SECONDS);

            if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring')) {
                throw new \RuntimeException('gd_webp_unavailable');
            }

            $absolute = $disk->path($original);
            $info = @getimagesize($absolute);
            if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
                throw new \RuntimeException('unsupported_image');
            }
            [$width, $height] = $info;
            if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
                throw new \RuntimeException('dimensions_out_of_range');
            }
            if ($width <= $maxWidth) {
                Cache::put($smallKey, 1, now()->addDays(30));
                Cache::forget($failureKey);

                return self::ORIGINAL;
            }

            // Decoded truecolor image plus decoder working rows (PNG) plus the file bytes.
            $restoreMemory = self::reserveMemory($width * $height * 8 + (int) @filesize($absolute) + 64 * 1024 * 1024);
            $bytes = @file_get_contents($absolute);
            $source = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
            unset($bytes);
            if ($source === false) {
                throw new \RuntimeException('decode_failed');
            }

            $newHeight = max(1, (int) round($height * $maxWidth / $width));
            $canvas = imagecreatetruecolor($maxWidth, $newHeight);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));
            if (! imagecopyresampled($canvas, $source, 0, 0, 0, 0, $maxWidth, $newHeight, $width, $height)) {
                throw new \RuntimeException('resize_failed');
            }

            $directory = dirname($target);
            $absoluteDirectory = $disk->path($directory);
            if (! is_dir($absoluteDirectory)) {
                @mkdir($absoluteDirectory, 0755, true);
                @chmod($absoluteDirectory, 0755);
            }
            $temp = tempnam($absoluteDirectory, 'tmp');
            if ($temp === false || ! imagewebp($canvas, $temp, self::QUALITY) || filesize($temp) === 0) {
                throw new \RuntimeException('write_failed');
            }
            @chmod($temp, 0644);
            // Same-directory rename: concurrent readers see either no file or the complete one.
            if (! rename($temp, $disk->path($target))) {
                throw new \RuntimeException('move_failed');
            }
            $temp = null;

            // The original may have been replaced and deleted while this ran; never leave its variant behind.
            if (! $disk->exists($original)) {
                $disk->delete($target);

                return self::FAILED;
            }

            Cache::forget($failureKey);

            return self::CREATED;
        } catch (Throwable $exception) {
            // The marker written above stays; the message is left out because it can hold server paths.
            Log::warning('Member photo variant could not be generated; the original is served instead.', [
                'variant' => $variant,
                'exception' => $exception::class,
                // Only this class's own fixed reason codes (plain RuntimeException); subclasses such as
                // database or filesystem exceptions carry SQL or paths in their messages.
                'reason' => $exception::class === \RuntimeException::class ? $exception->getMessage() : 'error',
            ]);

            return self::FAILED;
        } finally {
            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }
            unset($source, $canvas);
            if ($restoreMemory !== null) {
                @ini_set('memory_limit', $restoreMemory);
            }
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // The lock expires by itself after 30 seconds.
                }
            }
        }
    }

    /**
     * Make sure [needed] more bytes fit under memory_limit, raising it for this operation when it does not.
     *
     * @return string|null the previous limit to restore afterwards, or null when nothing was changed
     */
    private static function reserveMemory(int $needed): ?string
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit === '-1') {
            return null;
        }
        $bytes = self::bytes($limit);
        $required = memory_get_usage(true) + $needed;
        if ($bytes >= $required) {
            return null;
        }
        if (@ini_set('memory_limit', (string) $required) === false) {
            throw new \RuntimeException('Not enough memory to decode the image.');
        }

        return $limit;
    }

    private static function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
