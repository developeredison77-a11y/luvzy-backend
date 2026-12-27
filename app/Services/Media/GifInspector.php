<?php

declare(strict_types=1);

namespace App\Services\Media;

/**
 * Pure-PHP walk over the blocks of a GIF. It counts frames and checks their placement without decoding any pixel, so
 * a hostile file is judged before ImageMagick or GD allocate anything for it.
 */
final class GifInspector
{
    /**
     * @return array{frames: int, outside: bool}|null frames counted (stops at $maxFrames + 1) and whether any frame
     *                                                lies outside the logical screen; null for a malformed or truncated file.
     */
    public static function inspect(string $path, int $maxFrames): ?array
    {
        $size = @filesize($path);
        $handle = $size === false ? false : @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $header = fread($handle, 13);
            if ($header === false || strlen($header) < 13 || ! in_array(substr($header, 0, 6), ['GIF87a', 'GIF89a'], true)) {
                return null;
            }
            $screen = unpack('vwidth/vheight/Cpacked', substr($header, 6, 5));
            if (! self::skip($handle, $size, ($screen['packed'] & 0x80) ? 3 * (2 ** (($screen['packed'] & 7) + 1)) : 0)) {
                return null;
            }
            $frames = 0;
            $outside = false;
            while (($byte = fread($handle, 1)) !== false && $byte !== '') {
                switch (ord($byte)) {
                    case 0x3B:
                        return $frames > 0 ? ['frames' => $frames, 'outside' => $outside] : null;
                    case 0x21:
                        if (fread($handle, 1) === '' || ! self::skipSubBlocks($handle, $size)) {
                            return null;
                        }
                        break;
                    case 0x2C:
                        $descriptor = fread($handle, 9);
                        if ($descriptor === false || strlen($descriptor) < 9) {
                            return null;
                        }
                        $frame = unpack('vleft/vtop/vwidth/vheight/Cpacked', $descriptor);
                        $outside = $outside || $screen['width'] < $frame['left'] + $frame['width'] || $screen['height'] < $frame['top'] + $frame['height'];
                        if (++$frames > $maxFrames) {
                            return ['frames' => $frames, 'outside' => $outside];
                        }
                        if (! self::skip($handle, $size, ($frame['packed'] & 0x80) ? 3 * (2 ** (($frame['packed'] & 7) + 1)) : 0)
                            || fread($handle, 1) === ''
                            || ! self::skipSubBlocks($handle, $size)) {
                            return null;
                        }
                        break;
                    default:
                        return null;
                }
            }

            return null;
        } finally {
            fclose($handle);
        }
    }

    /** @param  resource  $handle */
    private static function skip($handle, int $fileSize, int $bytes): bool
    {
        $target = (int) ftell($handle) + $bytes;

        return $target <= $fileSize && fseek($handle, $target) === 0;
    }

    /** @param  resource  $handle */
    private static function skipSubBlocks($handle, int $fileSize): bool
    {
        while (true) {
            $length = fread($handle, 1);
            if ($length === false || $length === '') {
                return false;
            }
            if ($length === "\x00") {
                return true;
            }
            if (! self::skip($handle, $fileSize, ord($length))) {
                return false;
            }
        }
    }
}
