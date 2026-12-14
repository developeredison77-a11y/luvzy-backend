<?php

namespace Tests\Feature\Admin;

use App\Support\ImageNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ImageNormalizerTest extends TestCase
{
    /** @return array<string, array{0: int}> */
    public static function flatBackgrounds(): array
    {
        return ['black' => [0x000000], 'white' => [0xFFFFFF], 'flat blue' => [0x2040C0]];
    }

    #[DataProvider('flatBackgrounds')]
    public function test_a_flat_background_becomes_transparent_in_a_standard_canvas(int $background): void
    {
        $result = ImageNormalizer::normalize(self::coinJpeg($background));

        $this->assertTrue($result['background_removed']);
        $this->assertSame(ImageNormalizer::extension(), $result['extension']);
        $canvas = self::decode($result['bytes']);
        $this->assertSame([640, 480], [imagesx($canvas), imagesy($canvas)]);
        foreach ([[0, 0], [639, 0], [0, 479], [639, 479], [20, 240], [620, 240]] as [$x, $y]) {
            $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, $x, $y), "pixel {$x},{$y} should be transparent");
        }
        // The coin (centre of the canvas) stays opaque.
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 250, 240));
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 400, 240));
    }

    public function test_an_interior_dark_region_enclosed_by_the_subject_stays_opaque(): void
    {
        $canvas = self::decode(ImageNormalizer::normalize(self::coinJpeg(0x000000))['bytes']);

        // The black hole sits in the middle of the coin, which is the middle of the canvas: same colour as the background, not removed.
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 320, 240));
        $this->assertLessThan(40, (imagecolorat($canvas, 320, 240) >> 8) & 255);
    }

    public function test_the_subject_is_trimmed_and_centred_with_padding(): void
    {
        $canvas = self::decode(ImageNormalizer::normalize(self::coinJpeg(0x000000))['bytes']);

        [$minX, $minY, $maxX, $maxY] = self::opaqueBounds($canvas);
        $this->assertGreaterThanOrEqual((int) (480 * 0.06) - 3, $minY);
        $this->assertLessThanOrEqual(480 - (int) (480 * 0.06) + 3, $maxY);
        $this->assertEqualsWithDelta(320, ($minX + $maxX) / 2, 4);
        $this->assertEqualsWithDelta(240, ($minY + $maxY) / 2, 4);
        $this->assertGreaterThan(400, $maxY - $minY, 'the subject fills the padded box');
    }

    public function test_a_transparent_png_keeps_its_alpha_and_is_trimmed_and_standardized(): void
    {
        $src = imagecreatetruecolor(500, 400);
        imagealphablending($src, false);
        imagesavealpha($src, true);
        imagefill($src, 0, 0, 0x7F000000);
        imagefilledellipse($src, 250, 200, 200, 160, 0x00D4A017);
        ob_start();
        imagepng($src);
        $png = (string) ob_get_clean();

        $result = ImageNormalizer::normalize($png);

        $this->assertFalse($result['background_removed']);
        $canvas = self::decode($result['bytes']);
        $this->assertSame([640, 480], [imagesx($canvas), imagesy($canvas)]);
        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 0, 0));
        [, $minY, , $maxY] = self::opaqueBounds($canvas);
        $this->assertGreaterThan(400, $maxY - $minY, 'trimmed, then scaled up to fill the box');
        $this->assertEqualsWithDelta(240, ($minY + $maxY) / 2, 4);
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 320, 240));
    }

    public function test_a_photo_like_noisy_background_is_not_made_transparent_but_is_standardized(): void
    {
        mt_srand(7);
        $img = imagecreatetruecolor(400, 300);
        for ($y = 0; $y < 300; $y++) {
            for ($x = 0; $x < 400; $x++) {
                imagesetpixel($img, $x, $y, (mt_rand(0, 255) << 16) | (mt_rand(0, 255) << 8) | mt_rand(0, 255));
            }
        }
        imagefilledellipse($img, 200, 150, 160, 120, 0xD4A017);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $result = ImageNormalizer::normalize($png);

        $this->assertFalse($result['background_removed']);
        $canvas = self::decode($result['bytes']);
        $this->assertSame([640, 480], [imagesx($canvas), imagesy($canvas)]);
        // Nothing was cut out: the photo fills the padded box, corners of the box are opaque.
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 60, 60));
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 580, 420));
        // The padding around it is transparent.
        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 5, 5));
    }

    public function test_soft_shadow_mode_fades_a_grey_shadow_on_white_but_keeps_burlap_brown_and_gold(): void
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, 0xFFFFFF);
        // Soft shadow: concentric greys, darker towards the middle.
        for ($i = 0; $i < 8; $i++) {
            $g = 245 - $i * 6;
            imagefilledellipse($img, 200, 255, 240 - $i * 20, 50 - $i * 4, ($g << 16) | ($g << 8) | $g);
        }
        imagefilledellipse($img, 200, 150, 200, 160, 0xB08050);
        imagefilledellipse($img, 200, 150, 60, 60, 0xD4A017);
        ob_start();
        imagejpeg($img, null, 92);
        $jpeg = (string) ob_get_clean();

        $result = ImageNormalizer::normalize($jpeg, null, true);
        $canvas = self::decode($result['bytes']);

        $this->assertTrue($result['background_removed']);
        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 0, 0));
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 320, 200), 'the gold emblem is solid');
        $rgb = imagecolorat($canvas, 250, 160);
        $this->assertLessThanOrEqual(2, ($rgb >> 24) & 127, 'the burlap body is solid');
        $this->assertGreaterThan(120, ($rgb >> 16) & 255, 'the burlap stays brown');
        $this->assertGreaterThan(($rgb & 255) + 40, ($rgb >> 16) & 255, 'the burlap is not grey');
        // The shadow band under the body is translucent or gone, never a solid slab.
        $solid = 0;
        for ($x = 200; $x < 440; $x += 4) {
            for ($y = 420; $y < 440; $y++) {
                if (self::gdAlpha($canvas, $x, $y) <= 2) {
                    $solid++;
                }
            }
        }
        $this->assertSame(0, $solid);
    }

    public function test_a_white_interior_enclosed_by_a_dark_outline_stays_opaque(): void
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, 0xFFFFFF);
        imagefilledellipse($img, 200, 150, 220, 220, 0x000000);
        imagefilledellipse($img, 200, 150, 190, 190, 0xFFFFFF);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $result = ImageNormalizer::normalize($png);
        $canvas = self::decode($result['bytes']);

        $this->assertTrue($result['background_removed']);
        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 0, 0));
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 320, 240), 'the white inside the ring is subject, not background');
        $this->assertGreaterThan(240, (imagecolorat($canvas, 320, 240) >> 8) & 255);
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 320, 240 - 195), 'the outline itself is solid');
    }

    public function test_a_grey_subject_on_white_stays_opaque_with_its_own_colour(): void
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, 0xFFFFFF);
        imagefilledellipse($img, 200, 150, 200, 200, 0x909090);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $canvas = self::decode(ImageNormalizer::normalize($png)['bytes']);

        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 0, 0));
        foreach ([[320, 240], [260, 200], [380, 280]] as [$x, $y]) {
            $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, $x, $y));
            $this->assertEqualsWithDelta(0x90, imagecolorat($canvas, $x, $y) & 255, 4, 'the grey is not turned into translucent black');
        }
    }

    public function test_a_background_that_swallows_almost_everything_is_left_alone(): void
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, 0x000000);
        imagefilledrectangle($img, 195, 145, 204, 154, 0xD4A017);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $result = ImageNormalizer::normalize($png);
        $canvas = self::decode($result['bytes']);

        $this->assertFalse($result['background_removed']);
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 60, 60), 'the picture is kept whole, black included');
    }

    /** @return array<string, array{0: int}> */
    public static function outlineThicknesses(): array
    {
        return ['1px' => [1], '2px' => [2]];
    }

    #[DataProvider('outlineThicknesses')]
    public function test_a_thin_outline_in_a_large_upload_still_keeps_its_white_interior(int $thickness): void
    {
        $img = imagecreatetruecolor(2000, 1500);
        imagefill($img, 0, 0, 0xFFFFFF);
        imagesetthickness($img, $thickness);
        imageellipse($img, 1000, 750, 1400, 1400, 0x000000);
        imagefilledellipse($img, 1000, 750, 300, 300, 0xD4A017);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $result = ImageNormalizer::normalize($png);
        $canvas = self::decode($result['bytes']);

        $this->assertTrue($result['background_removed']);
        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 0, 0));
        // White interior between the gold disc and the outline (the ring spans the canvas height: 1400 px -> 422 px).
        foreach ([[320 + 120, 240], [320, 240 + 120], [320 - 100, 240 - 100]] as [$x, $y]) {
            $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, $x, $y), "interior {$x},{$y} must stay opaque");
            $this->assertGreaterThan(240, imagecolorat($canvas, $x, $y) & 255);
        }
    }

    public function test_a_silver_coin_with_a_dark_centre_on_white_keeps_its_colour(): void
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, 0xFFFFFF);
        imagefilledellipse($img, 200, 150, 220, 220, 0xC0C0C0);
        imagefilledellipse($img, 200, 150, 60, 60, 0x404040);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $canvas = self::decode(ImageNormalizer::normalize($png)['bytes']);

        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 0, 0));
        foreach ([[320 + 100, 240], [320 - 100, 240 + 40], [320, 240 - 120]] as [$x, $y]) {
            $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, $x, $y));
            $this->assertEqualsWithDelta(0xC0, imagecolorat($canvas, $x, $y) & 255, 6, 'silver is not turned into translucent black');
        }
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 320, 240));
        $this->assertEqualsWithDelta(0x40, imagecolorat($canvas, 320, 240) & 255, 6);
    }

    public function test_a_pale_blue_subject_on_white_keeps_its_colour(): void
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, 0xFFFFFF);
        imagefilledellipse($img, 200, 150, 220, 160, 0xCCE8FF);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $canvas = self::decode(ImageNormalizer::normalize($png)['bytes']);

        $this->assertGreaterThanOrEqual(120, self::gdAlpha($canvas, 0, 0));
        $this->assertLessThanOrEqual(2, self::gdAlpha($canvas, 320, 240));
        $rgb = imagecolorat($canvas, 320, 240);
        $this->assertEqualsWithDelta(0xCC, ($rgb >> 16) & 255, 6);
        $this->assertEqualsWithDelta(0xFF, $rgb & 255, 6);
    }

    public function test_a_blue_rim_on_black_keeps_a_solid_colour_at_its_edge(): void
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, 0x000000);
        imagefilledellipse($img, 200, 150, 240, 200, 0x0050FF);
        imagefilledellipse($img, 200, 150, 200, 160, 0xD4A017);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $canvas = self::decode(ImageNormalizer::normalize($png)['bytes']);

        // Every (nearly) opaque pixel on the left rim row is the blue, never a washed-out cyan: red stays low, blue stays high.
        $seen = 0;
        for ($x = 0; $x < 106; $x++) { // the blue band is x 68..107; the gold disc starts after it
            $a = self::gdAlpha($canvas, $x, 240);
            if ($a >= 120) {
                continue;
            }
            $seen++;
            $rgb = imagecolorat($canvas, $x, 240);
            if ($a <= 20) {
                $this->assertLessThan(70, ($rgb >> 16) & 255, "red at x={$x}");
                $this->assertGreaterThan(200, $rgb & 255, "blue at x={$x}");
                $this->assertLessThan(130, ($rgb >> 8) & 255, "green at x={$x}");
            }
        }
        $this->assertGreaterThan(10, $seen);
    }

    public function test_it_is_deterministic(): void
    {
        $jpeg = self::coinJpeg(0x000000);

        $this->assertSame(ImageNormalizer::normalize($jpeg)['bytes'], ImageNormalizer::normalize($jpeg)['bytes']);
    }

    public function test_is_normalized_recognises_its_own_output_only(): void
    {
        $this->assertFalse(ImageNormalizer::isNormalized(self::coinJpeg(0x000000)));
        $this->assertTrue(ImageNormalizer::isNormalized(ImageNormalizer::normalize(self::coinJpeg(0x000000))['bytes']));
        $this->assertTrue(ImageNormalizer::isNormalized(ImageNormalizer::normalize(self::coinJpeg(0x000000), 'png')['bytes']));
    }

    public function test_undecodable_input_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImageNormalizer::normalize('not an image');
    }

    /** A gold coin (ellipse) with a black hole in its middle on a flat background, as a JPEG. */
    private static function coinJpeg(int $background): string
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, $background);
        imagefilledellipse($img, 200, 150, 200, 160, 0xD4A017);
        imagefilledellipse($img, 200, 150, 30, 30, 0x000000);
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }

    private static function decode(string $bytes): \GdImage
    {
        $image = imagecreatefromstring($bytes);
        self::assertNotFalse($image);
        imagepalettetotruecolor($image);

        return $image;
    }

    private static function gdAlpha(\GdImage $image, int $x, int $y): int
    {
        return (imagecolorat($image, $x, $y) >> 24) & 127;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private static function opaqueBounds(\GdImage $image): array
    {
        $minX = $minY = PHP_INT_MAX;
        $maxX = $maxY = -1;
        for ($y = 0; $y < imagesy($image); $y++) {
            for ($x = 0; $x < imagesx($image); $x++) {
                if (self::gdAlpha($image, $x, $y) < 64) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }

        return [$minX, $minY, $maxX, $maxY];
    }
}
