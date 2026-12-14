<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Pure GD image standardizer for catalog pictures (coin packages, gifts). Every image comes out as the same thing: a
 * 640x480 transparent canvas, subject trimmed, centred and fitted with padding, saved as WebP with alpha (PNG when GD has no
 * WebP). A solid background (black, white, any flat colour) is removed by flood-filling from the border, so regions
 * enclosed by the subject are never touched. Deterministic: the same bytes always give the same output.
 */
final class ImageNormalizer
{
    public const WIDTH = 640;

    public const HEIGHT = 480;

    /** Longest side the working copy is shrunk to before any pixel work (speed and memory); the canvas is only 640 wide. */
    public const WORK_MAX = 800;

    /** Padding on every side of the canvas, as a share of it. */
    public const PADDING = 0.06;

    /** Chebyshev colour distance up to which a pixel is background (alpha 0). */
    private const T1 = 24;

    /** Border pixels must sit within this distance of their median colour to call the background solid. */
    private const BORDER_TOLERANCE = 20;

    /** Share of the border that must be that colour. */
    private const BORDER_SHARE = 0.6;

    /** Alpha (0-255) above which a pixel counts as subject for trimming. */
    private const TRIM_ALPHA = 8;

    /** A background whose darkest channel is at least this is "light": shadows and reflections on it fade out softly. */
    private const LIGHT_BACKGROUND = 200;

    /**
     * On a light background only LIGHT pixels may be soft shadow or reflection: the darkest channel must be at least this.
     * Darker pixels (outlines, grey or silver subjects, dark shadow cores) stop the fill, so nothing enclosed by them is reached.
     */
    private const SOFT_MIN = 150;

    /** Of those light pixels, ones with at most this spread between channels are neutral grey shadow, not gold or burlap. */
    private const SOFT_CHROMA = 40;

    /** ... and ones whose darkest channel is at least this are a near-white reflection or tint whatever their hue. */
    private const SOFT_PALE = 200;

    /** @var array<string, string> */
    private const FORMATS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    /** Extension of the format every normalized image is stored in. */
    public static function extension(): string
    {
        return self::webpAvailable() ? 'webp' : 'png';
    }

    /**
     * @param  string|null  $extension  'png' to force png; null uses extension()
     * @param  bool  $softShadows  offline mode for light backgrounds: grey shadows and pale reflections around the subject fade out
     *                             softly. Off by default (uploads): it cannot tell a silver subject from a grey shadow, so only
     *                             pixels within T1 of the background colour are removed and shadows stay as a light haze.
     * @return array{bytes: string, extension: string, background_removed: bool}
     *
     * @throws InvalidArgumentException when the bytes are not a decodable png/jpeg/webp within the size limit
     */
    public static function normalize(string $bytes, ?string $extension = null, bool $softShadows = false): array
    {
        $extension ??= self::extension();
        $image = self::decode($bytes);
        $work = self::shrink($image);
        [$trimmed, $removed] = self::cutOut($work, self::hasAlpha($bytes), $softShadows);
        $canvas = self::fit($trimmed);

        return ['bytes' => self::write($canvas, $extension), 'extension' => $extension, 'background_removed' => $removed];
    }

    /** True when the bytes already are a normalized image: 640x480 webp/png with transparent corners. */
    public static function isNormalized(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] !== self::WIDTH || $info[1] !== self::HEIGHT || ! in_array($info['mime'], ['image/webp', 'image/png'], true)) {
            return false;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return false;
        }
        foreach ([[0, 0], [self::WIDTH - 1, 0], [0, self::HEIGHT - 1], [self::WIDTH - 1, self::HEIGHT - 1]] as [$x, $y]) {
            if (((imagecolorat($image, $x, $y) >> 24) & 127) < 120) {
                return false;
            }
        }

        return true;
    }

    private static function webpAvailable(): bool
    {
        return function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false) === true;
    }

    private static function decode(string $bytes): \GdImage
    {
        $info = @getimagesizefromstring($bytes);
        // Dimensions are read from the header first: a decompression bomb is refused before GD allocates anything.
        if ($info === false || ! isset(self::FORMATS[$info['mime']]) || $info[0] > CoinPackageImage::MAX_PIXELS || $info[1] > CoinPackageImage::MAX_PIXELS || $info[0] < 1 || $info[1] < 1) {
            throw new InvalidArgumentException('Unsupported or oversized image.');
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new InvalidArgumentException('The image could not be decoded.');
        }
        imagepalettetotruecolor($image);

        return $image;
    }

    private static function hasAlpha(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        return $info !== false && $info['mime'] !== 'image/jpeg';
    }

    /** Working copy: truecolor with alpha, longest side at most WORK_MAX. */
    private static function shrink(\GdImage $image): \GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1.0, self::WORK_MAX / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = self::blank($nw, $nh);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $out;
    }

    private static function blank(int $w, int $h): \GdImage
    {
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, 0x7F000000);

        return $out;
    }

    /**
     * Removes a solid background (when there is one), then trims to the subject.
     *
     * @return array{0: \GdImage, 1: bool} trimmed image and whether a background was removed
     */
    private static function cutOut(\GdImage $img, bool $mayHaveAlpha, bool $softShadows): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $n = $w * $h;

        /** @var list<int> $px ARGB as GD reports it (7-bit alpha, 127 = transparent) */
        $px = [];
        $transparent = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $px[] = imagecolorat($img, $x, $y);
            }
        }
        if ($mayHaveAlpha) {
            foreach ($px as $c) {
                if ($c >= 0x40000000) {
                    $transparent++;
                }
            }
        }

        $alpha = str_repeat("\xFF", $n); // 8-bit, 255 = opaque
        $override = [];
        $bgIndexes = [];
        $removed = false;
        $meaningful = $mayHaveAlpha && $transparent * 200 >= $n;
        if ($meaningful) {
            for ($i = 0; $i < $n; $i++) {
                $a = ($px[$i] >> 24) & 127;
                if ($a !== 0) {
                    $alpha[$i] = chr((int) round((127 - $a) * 255 / 127));
                }
            }
        } else {
            $bg = self::solidBackground($px, $w, $h);
            if ($bg !== null) {
                $removed = self::floodBackground($px, $w, $h, $bg, $alpha, $override, $bgIndexes, $softShadows);
            }
        }

        [$minX, $minY, $maxX, $maxY] = self::bounds($alpha, $w, $h);
        if ($maxX < 0) {
            // Nothing visible: keep the whole picture rather than produce an empty canvas.
            [$minX, $minY, $maxX, $maxY] = [0, 0, $w - 1, $h - 1];
            $alpha = str_repeat("\xFF", $n);
            $override = [];
            $bgIndexes = [];
            $removed = false;
        }

        // Mean subject colour: what fully transparent pixels carry, so resampling never bleeds a dark or white fringe in.
        $r = $g = $b = $count = 0;
        for ($i = 0; $i < $n; $i += 11) {
            if ($alpha[$i] === "\xFF") {
                $c = $px[$i];
                $r += ($c >> 16) & 255;
                $g += ($c >> 8) & 255;
                $b += $c & 255;
                $count++;
            }
        }
        $fill = 0x7F000000 | ($count > 0 ? (intdiv($r, $count) << 16) | (intdiv($g, $count) << 8) | intdiv($b, $count) : 0);

        // Trimmed copy of the working image (raw copy, alpha included), then only the pixels that changed are written.
        $tw = $maxX - $minX + 1;
        $th = $maxY - $minY + 1;
        $out = self::blank($tw, $th);
        imagecopy($out, $img, 0, 0, $minX, $minY, $tw, $th);
        $set = static function (int $i, int $color) use ($out, $w, $minX, $minY, $tw, $th): void {
            $x = $i % $w - $minX;
            $y = intdiv($i, $w) - $minY;
            if ($x >= 0 && $y >= 0 && $x < $tw && $y < $th) {
                imagesetpixel($out, $x, $y, $color);
            }
        };
        foreach ($bgIndexes as $i) {
            $set($i, $fill);
        }
        if ($meaningful) {
            for ($i = 0; $i < $n; $i++) {
                if ($alpha[$i] === "\0") {
                    $set($i, $fill);
                }
            }
        }
        foreach ($override as $i => $color) {
            $set($i, $color);
        }

        return [$out, $removed];
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} minX, minY, maxX, maxY of alpha above TRIM_ALPHA; maxX is -1 when there is none */
    private static function bounds(string $alpha, int $w, int $h): array
    {
        $from = '';
        $to = '';
        for ($v = 0; $v < 256; $v++) {
            $from .= chr($v);
            $to .= $v > self::TRIM_ALPHA ? "\1" : "\0";
        }
        $mask = strtr($alpha, $from, $to);
        $minX = $w;
        $maxX = -1;
        $minY = -1;
        $maxY = -1;
        for ($y = 0; $y < $h; $y++) {
            $row = substr($mask, $y * $w, $w);
            $lead = strspn($row, "\0");
            if ($lead === $w) {
                continue;
            }
            $minY = $minY < 0 ? $y : $minY;
            $maxY = $y;
            $minX = min($minX, $lead);
            $maxX = max($maxX, strlen(rtrim($row, "\0")) - 1);
        }

        return $maxX < 0 ? [0, 0, -1, -1] : [$minX, $minY, $maxX, $maxY];
    }

    /**
     * The border colour when the border is a flat colour (most border pixels within tolerance of their median), else null.
     *
     * @param  list<int>  $px
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function solidBackground(array $px, int $w, int $h): ?array
    {
        $idx = [];
        for ($x = 0; $x < $w; $x++) {
            $idx[] = $x;
            $idx[] = ($h - 1) * $w + $x;
        }
        for ($y = 1; $y < $h - 1; $y++) {
            $idx[] = $y * $w;
            $idx[] = $y * $w + $w - 1;
        }
        $rs = $gs = $bs = [];
        foreach ($idx as $i) {
            $rs[] = ($px[$i] >> 16) & 255;
            $gs[] = ($px[$i] >> 8) & 255;
            $bs[] = $px[$i] & 255;
        }
        sort($rs);
        sort($gs);
        sort($bs);
        $mid = intdiv(count($idx), 2);
        $bg = [$rs[$mid], $gs[$mid], $bs[$mid]];

        $near = 0;
        foreach ($idx as $i) {
            $c = $px[$i];
            if (max(abs((($c >> 16) & 255) - $bg[0]), abs((($c >> 8) & 255) - $bg[1]), abs(($c & 255) - $bg[2])) <= self::BORDER_TOLERANCE) {
                $near++;
            }
        }

        return $near >= self::BORDER_SHARE * count($idx) ? $bg : null;
    }

    /**
     * Flood-fills (iterative, 4-connected) from every border pixel through pixels within T1 of the background colour: those
     * get alpha 0. In soft-shadow mode (light backgrounds only) the fill also runs through the soft grey shadows and pale reflections around the
     * subject (neutral or nearly white pixels, never gold or burlap), which fade out smoothly. Subject pixels touching the
     * region get the smallest alpha that lets their colour be un-mixed from the background, so no dark or white halo is left.
     *
     * @param  list<int>  $px
     * @param  array{0: int, 1: int, 2: int}  $bg
     * @param  array<int, int>  $override  replacement GD colours for soft and edge pixels
     * @param  list<int>  $bgIndexes  pixels that end up fully transparent
     * @return bool false when the fill would have eaten nearly the whole picture (then nothing is changed)
     */
    private static function floodBackground(array $px, int $w, int $h, array $bg, string &$alpha, array &$override, array &$bgIndexes, bool $softShadows): bool
    {
        $n = $w * $h;
        [$br, $bgG, $bb] = $bg;
        $light = $softShadows && min($bg) >= self::LIGHT_BACKGROUND;

        // Distance of every pixel to the background colour, one byte each.
        $dist = str_repeat("\xFF", $n);
        for ($i = 0; $i < $n; $i++) {
            $c = $px[$i];
            $d = max(abs((($c >> 16) & 255) - $br), abs((($c >> 8) & 255) - $bgG), abs(($c & 255) - $bb));
            $dist[$i] = chr($d > 255 ? 255 : $d);
        }

        $t1 = self::T1;
        $state = str_repeat("\0", $n); // 0 unseen, 1 background, 2 edge, 3 soft (the fill passes through)
        $stack = [];
        $soft = [];
        $edge = [];
        $seeds = [];
        for ($x = 0; $x < $w; $x++) {
            $seeds[] = $x;
            $seeds[] = ($h - 1) * $w + $x;
        }
        for ($y = 1; $y < $h - 1; $y++) {
            $seeds[] = $y * $w;
            $seeds[] = $y * $w + $w - 1;
        }
        foreach ($seeds as $i) {
            if ($state[$i] === "\0" && ord($dist[$i]) <= $t1) {
                $state[$i] = "\1";
                $stack[] = $i;
                $bgIndexes[] = $i;
            }
        }

        while ($stack !== []) {
            $i = array_pop($stack);
            $fromSoft = $state[$i] === "\3";
            $x = $i % $w;
            $neighbours = [];
            if ($x > 0) {
                $neighbours[] = $i - 1;
            }
            if ($x < $w - 1) {
                $neighbours[] = $i + 1;
            }
            if ($i >= $w) {
                $neighbours[] = $i - $w;
            }
            if ($i < $n - $w) {
                $neighbours[] = $i + $w;
            }
            foreach ($neighbours as $j) {
                if ($state[$j] !== "\0") {
                    continue;
                }
                if (ord($dist[$j]) <= $t1) {
                    // Soft pixels never step into background pixels: the fill only goes bg to bg, bg to soft, soft to soft.
                    if ($fromSoft) {
                        continue;
                    }
                    $state[$j] = "\1";
                    $stack[] = $j;
                    $bgIndexes[] = $j;

                    continue;
                }
                if ($light) {
                    $c = $px[$j];
                    $r = ($c >> 16) & 255;
                    $g = ($c >> 8) & 255;
                    $b = $c & 255;
                    $lo = min($r, $g, $b);
                    if ($lo >= self::SOFT_MIN && (max($r, $g, $b) - $lo <= self::SOFT_CHROMA || $lo >= self::SOFT_PALE)) {
                        $state[$j] = "\3";
                        $stack[] = $j;
                        $soft[] = $j;

                        continue;
                    }
                }
                $state[$j] = "\2";
                $edge[] = $j;
            }
        }

        // A background that swallows (nearly) everything means the picture has no real subject colour: leave it alone.
        if ($bgIndexes === [] || count($bgIndexes) + count($soft) > 0.97 * $n) {
            $bgIndexes = [];

            return false;
        }

        $alpha = strtr($state, "\0\1\2\3", "\xFF\x00\xFF\xFF");
        foreach ($soft as $i) {
            self::unmix($px[$i], $bg, self::minimalAlpha($px[$i], $bg), $i, $alpha, $override);
        }
        foreach ($edge as $i) {
            // Edge pixels are a blend of background and the subject next to them: take that subject colour from the
            // opaque neighbour farthest from the background and solve for the blend (true matting). Without such a
            // neighbour, fall back to the smallest alpha that makes the pixel a valid blend.
            $c = $px[$i];
            $x = $i % $w;
            $best = -1;
            foreach ([$x > 0 ? $i - 1 : -1, $x < $w - 1 ? $i + 1 : -1, $i >= $w ? $i - $w : -1, $i < $n - $w ? $i + $w : -1] as $j) {
                if ($j >= 0 && $state[$j] === "\0" && ($best < 0 || ord($dist[$j]) > ord($dist[$best]))) {
                    $best = $j;
                }
            }
            $a = null;
            if ($best >= 0 && ord($dist[$best]) >= 40) {
                $fg = [($px[$best] >> 16) & 255, ($px[$best] >> 8) & 255, $px[$best] & 255];
                $mix = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
                $dot = $len = 0;
                foreach ([0, 1, 2] as $k) {
                    $dot += ($mix[$k] - $bg[$k]) * ($fg[$k] - $bg[$k]);
                    $len += ($fg[$k] - $bg[$k]) ** 2;
                }
                $a = max(self::minimalAlpha($c, $bg), min(1.0, $dot / $len));
            }
            self::unmix($c, $bg, $a ?? self::minimalAlpha($c, $bg), $i, $alpha, $override);
        }

        return true;
    }

    /** Smallest alpha at which the colour is a valid blend of some colour over the background. */
    private static function minimalAlpha(int $color, array $bg): float
    {
        $mix = [($color >> 16) & 255, ($color >> 8) & 255, $color & 255];
        $a = 0.0;
        foreach ([0, 1, 2] as $k) {
            $a = max($a, $bg[$k] >= 128 ? ($bg[$k] - $mix[$k]) / $bg[$k] : ($mix[$k] - $bg[$k]) / (255 - $bg[$k]));
        }

        return $a;
    }

    /**
     * Records alpha and the colour with the background un-mixed for one pixel.
     *
     * @param  array{0: int, 1: int, 2: int}  $bg
     * @param  array<int, int>  $override
     */
    private static function unmix(int $color, array $bg, float $a, int $i, string &$alpha, array &$override): void
    {
        $mix = [($color >> 16) & 255, ($color >> 8) & 255, $color & 255];
        $a8 = max(1, min(255, (int) round($a * 255)));
        $a = $a8 / 255;
        $alpha[$i] = chr($a8);
        $out = 0;
        foreach ([0, 1, 2] as $k) {
            $out = ($out << 8) | max(0, min(255, (int) round(($mix[$k] - (1 - $a) * $bg[$k]) / $a)));
        }
        // GD alpha is 7-bit and inverted: 0 opaque, 127 transparent.
        $override[$i] = ((127 - ($a8 >> 1)) << 24) | $out;
    }

    /** Fits the trimmed subject into the transparent standard canvas, centred, keeping the aspect ratio. */
    private static function fit(\GdImage $subject): \GdImage
    {
        $tw = imagesx($subject);
        $th = imagesy($subject);
        $boxW = self::WIDTH * (1 - 2 * self::PADDING);
        $boxH = self::HEIGHT * (1 - 2 * self::PADDING);
        $scale = min($boxW / $tw, $boxH / $th);
        $dw = max(1, (int) round($tw * $scale));
        $dh = max(1, (int) round($th * $scale));
        $canvas = self::blank(self::WIDTH, self::HEIGHT);
        imagecopyresampled($canvas, $subject, intdiv(self::WIDTH - $dw, 2), intdiv(self::HEIGHT - $dh, 2), 0, 0, $dw, $dh, $tw, $th);

        return $canvas;
    }

    private static function write(\GdImage $canvas, string $extension): string
    {
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        ob_start();
        try {
            if ($extension === 'webp') {
                imagewebp($canvas, null, 85);
            } else {
                imagepng($canvas, null, 9);
            }
        } finally {
            $bytes = (string) ob_get_clean();
        }
        if ($bytes === '') {
            throw new InvalidArgumentException('The image could not be encoded.');
        }

        return $bytes;
    }
}
