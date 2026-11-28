<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Media\MediaMetadataStripper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One-off for deployments: profile photos stored before metadata stripping existed (admin uploads in particular) may
 * still carry EXIF/GPS. This re-encodes every stored photo under user-profile-images/ through the same stripper the
 * upload paths use and replaces the file in place (same path, so database references stay valid).
 */
final class StripProfileImageMetadata extends Command
{
    protected $signature = 'media:strip-profile-images {--dry-run : Only report what would change; no file is written}';

    protected $description = 'Re-strip EXIF/GPS and other metadata from stored profile images (one-off after deploying metadata stripping)';

    /** libgd stamps every JPEG it writes with this fixed comment; it carries no member data. */
    private const GD_COMMENT = '~\ACREATOR: gd-jpeg v\d{1,2}\.\d{1,2} \(using IJG JPEG v\d{1,3}\), (?:quality = \d{1,3}|default quality)\n?\z~';

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public function handle(MediaMetadataStripper $stripper): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $disk = Storage::disk('local');
        $changed = $unchanged = $failed = 0;

        foreach ($disk->allFiles('user-profile-images') as $path) {
            if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                continue;
            }

            // Re-encoding is lossy: files that provably carry no metadata are left alone, so the command can be repeated.
            $original = (string) file_get_contents($disk->path($path));
            if ($this->hasMetadata($original) === false) {
                $unchanged++;

                continue;
            }

            try {
                $clean = $stripper->image($disk->path($path), 'profile_image');
            } catch (ValidationException|Throwable) {
                $failed++;
                $this->warn("Skipped {$path}: it could not be re-encoded; the original was left untouched.");

                continue;
            }

            try {
                $cleaned = (string) file_get_contents($clean->path);
                if ($cleaned === '' || $cleaned === $original) {
                    $unchanged++;

                    continue;
                }
                if (! $dryRun && ! $disk->put($path, $cleaned)) {
                    $failed++;
                    $this->warn("Skipped {$path}: the cleaned file could not be written.");

                    continue;
                }
                $changed++;
                $this->line(($dryRun ? 'Would re-strip ' : 'Re-stripped ').$path);
            } finally {
                $clean->discard();
            }
        }

        $verb = $dryRun ? 'would be rewritten' : 'rewritten';
        $this->info("{$changed} profile images {$verb}, {$unchanged} already clean, {$failed} skipped.".($dryRun ? ' Dry run: nothing was written.' : ''));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Whether the image carries EXIF/XMP/IPTC/comment/text metadata: true or false for a recognised JPEG, PNG or WebP
     * (colour profiles do not count), null when the format cannot be parsed (the stripper then decides).
     */
    private function hasMetadata(string $bytes): ?bool
    {
        $length = strlen($bytes);
        if (str_starts_with($bytes, "\xFF\xD8")) {
            $offset = 2;
            while ($offset + 4 <= $length && $bytes[$offset] === "\xFF") {
                $marker = ord($bytes[$offset + 1]);
                if ($marker === 0xFF) {
                    $offset++;

                    continue;
                }
                if ($marker === 0xDA || $marker === 0xD9) {
                    return false;
                }
                $segmentLength = (int) unpack('n', substr($bytes, $offset + 2, 2))[1];
                if ($marker === 0xFE && preg_match(self::GD_COMMENT, substr($bytes, $offset + 4, $segmentLength - 2)) === 1) {
                    $offset += 2 + $segmentLength;

                    continue;
                }
                if (in_array($marker, [0xE1, 0xED, 0xFE], true)) { // APP1 (EXIF/XMP), APP13 (IPTC), COM
                    return true;
                }
                $offset += 2 + $segmentLength;
            }

            return null;
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $offset = 8;
            while ($offset + 8 <= $length) {
                $chunkLength = (int) unpack('N', substr($bytes, $offset, 4))[1];
                $type = substr($bytes, $offset + 4, 4);
                if (in_array($type, ['tEXt', 'zTXt', 'iTXt', 'eXIf'], true)) {
                    return true;
                }
                if ($type === 'IEND') {
                    return false;
                }
                $offset += 12 + $chunkLength;
            }

            return null;
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            $offset = 12;
            while ($offset + 8 <= $length) {
                $type = substr($bytes, $offset, 4);
                if ($type === 'EXIF' || $type === 'XMP ') {
                    return true;
                }
                $offset += 8 + (int) unpack('V', substr($bytes, $offset + 4, 4))[1] + ((int) unpack('V', substr($bytes, $offset + 4, 4))[1] & 1);
            }

            return false;
        }

        return null;
    }
}
