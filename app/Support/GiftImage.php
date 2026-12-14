<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Optional gift image: a non-sensitive picture on the `public` disk, served statically as
 * `/storage/gifts/{gift_id}/{uuid}.{ext}`. Mirrors CoinPackageImage (same pixel limits and GD re-encode; gift files stay at 1 MB). The file name is
 * random and new for every upload, so the URL is its own cache-busting version.
 *
 * Call gifts and requests snapshot the path, so a file that history still points at is never deleted.
 */
final class GiftImage
{
    public const DIRECTORY = 'gifts';

    public const MAX_KB = 1024;

    public const MAX_PIXELS = CoinPackageImage::MAX_PIXELS;

    public const MIN_PIXELS = CoinPackageImage::MIN_PIXELS;

    public const PATTERN = '#^gifts/\d+/[A-Za-z0-9-]+\.(jpg|png|webp)$#';

    /** @return array{bytes: string, extension: string} */
    public static function encode(UploadedFile $file): array
    {
        return CoinPackageImage::encode($file);
    }

    /** Writes an encoded image under a fresh random name and returns its path. */
    public static function put(int $giftId, array $encoded): string
    {
        $path = self::DIRECTORY.'/'.$giftId.'/'.Str::uuid()->toString().'.'.$encoded['extension'];
        // The public disk does not throw on write errors: a false result must not commit a path to a missing file.
        if (! Storage::disk('public')->put($path, $encoded['bytes'])) {
            throw new \RuntimeException('Gift image could not be stored.');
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

    /**
     * Deletes the file once the surrounding transaction commits, and only when no call gift or request snapshot still
     * uses it (the catalog row may already point elsewhere; history may not).
     */
    public static function deleteIfUnreferenced(?string $path): void
    {
        if ($path === null || preg_match(self::PATTERN, $path) !== 1) {
            return;
        }
        // The path is gifts/{gift id}/...: snapshots of it always carry that gift_id, so the gift_id index scopes the check.
        $giftId = (int) explode('/', $path)[1];
        DB::afterCommit(static function () use ($path, $giftId): void {
            $used = CallGift::query()->where('gift_id', $giftId)->where('gift_image_path', $path)->exists()
                || CallGiftRequest::query()->where('gift_id', $giftId)->where('gift_image_path', $path)->exists();
            if (! $used) {
                self::delete($path);
            }
        });
    }

    /** Absolute, unauthenticated URL of a stored image, or null when there is none. */
    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return url('storage/'.$path);
    }
}
