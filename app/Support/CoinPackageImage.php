<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Optional coin package image: a non-sensitive marketing picture on the `public` disk, served statically as
 * `/storage/coin-packages/{package_id}/{uuid}.{ext}` (nginx, no PHP). The file name is random and new for every upload,
 * so the URL itself is the cache-busting version and clients may cache it forever.
 */
final class CoinPackageImage
{
    public const DIRECTORY = 'coin-packages';

    public const MAX_KB = 5120;

    public const MAX_PIXELS = 2048;

    public const MIN_PIXELS = 64;

    public const PATTERN = '#^coin-packages/\d+/[A-Za-z0-9-]+\.(jpg|png|webp)$#';

    /**
     * Decodes the upload with GD (format detected from the bytes, not the client's claim; a file GD cannot decode is refused)
     * and standardizes it through ImageNormalizer: a solid background is made transparent and the picture comes out as a 640x480
     * transparent webp (png without GD webp). Metadata (EXIF, GPS) and anything appended to the file are dropped.
     *
     * @return array{bytes: string, extension: string}
     */
    public static function encode(UploadedFile $file): array
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw ValidationException::withMessages(['image' => 'The image could not be read. Upload a valid png, jpg or webp file.']);
        }

        try {
            $normalized = ImageNormalizer::normalize($bytes);
        } catch (\InvalidArgumentException|\ValueError|\ErrorException) {
            throw ValidationException::withMessages(['image' => 'The image could not be read. Upload a valid png, jpg or webp file.']);
        }

        return ['bytes' => $normalized['bytes'], 'extension' => $normalized['extension']];
    }

    /** Writes an encoded image under a fresh random name and returns its path. */
    public static function put(int $packageId, array $encoded): string
    {
        $path = self::DIRECTORY.'/'.$packageId.'/'.Str::uuid()->toString().'.'.$encoded['extension'];
        // The public disk does not throw on write errors: a false result must not commit a path to a missing file.
        if (! Storage::disk('public')->put($path, $encoded['bytes'])) {
            throw new \RuntimeException('Coin image could not be stored.');
        }

        return $path;
    }

    /** Deletes a stored image. Refuses any path that is not one this class wrote. */
    public static function delete(?string $path): void
    {
        if ($path !== null && preg_match(self::PATTERN, $path) === 1) {
            Storage::disk('public')->delete($path);
        }
    }

    /** Absolute, unauthenticated URL of a stored image, or null when there is none. */
    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        // Built like MemberPhoto URLs: the request host outside production (reachable from a phone via adb reverse or a LAN
        // address), the pinned canonical APP_URL in production (AppServiceProvider::pinCanonicalUrlInProduction).
        return url('storage/'.$path);
    }
}
