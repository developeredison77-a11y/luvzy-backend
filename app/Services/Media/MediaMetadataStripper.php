<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Services\Stories\StoryMediaInspector;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Removes embedded metadata (EXIF/GPS, XMP, IPTC, text chunks; MP4/WebM tags, chapters and data tracks) from member
 * uploads before they are stored. Images are re-encoded (Imagick when installed, GD otherwise) after applying the EXIF
 * orientation; videos are remuxed with ffmpeg without re-encoding. When stripping is not possible the upload is
 * rejected: raw media is never stored.
 */
class MediaMetadataStripper
{
    /** mime => [output muxer, extension, input demuxer pinned with -f so ffmpeg never auto-detects the container]. */
    private const VIDEO_FORMATS = [
        'video/mp4' => ['mp4', 'mp4', 'mov,mp4,m4a,3gp,3g2,mj2'],
        'video/webm' => ['webm', 'webm', 'matroska,webm'],
    ];

    /** Spare memory kept free on top of the pixel buffers GD needs (decoder state, output buffers, the PHP runtime). */
    private const GD_MEMORY_HEADROOM_BYTES = 8 * 1024 * 1024;

    /** Frames x canvas width x canvas height above which an animated GIF is reduced to its first frame instead of being coalesced. */
    private const GIF_MAX_ANIMATION_PIXELS = 20_000_000;

    /** A GIF with more frames than this is refused. */
    private const GIF_MAX_FRAMES = 300;

    /** @var list<string> Temp files created by this process; removed at shutdown in case a fatal error skipped cleanup. */
    private static array $temporaryPaths = [];

    private static bool $shutdownRegistered = false;

    /** @param  'auto'|'gd'|'imagick'  $imageDriver  Forced driver (tests); 'auto' prefers Imagick. */
    public function __construct(private readonly string $imageDriver = 'auto') {}

    public function strip(UploadedFile $file, string $field = 'media', ?int $maxVideoDurationSeconds = null): StrippedMedia
    {
        $mime = (string) $file->getMimeType();

        return str_starts_with($mime, 'video/')
            ? $this->video($file->getPathname(), $mime, $field, $maxVideoDurationSeconds)
            : $this->image($file->getPathname(), $field);
    }

    public function image(string $source, string $field = 'media'): StrippedMedia
    {
        // HEIC/HEIF is stored as JPEG (browsers and the apps cannot all show it); the others keep their format.
        $detected = app(ImageFormatSupport::class)->detect($source);
        $extension = match ($detected) {
            'jpeg', 'heic' => 'jpg',
            'png' => 'png',
            'webp' => 'webp',
            'gif' => 'gif',
            default => null,
        };
        $expectedType = match ($extension) {
            'jpg' => IMAGETYPE_JPEG,
            'png' => IMAGETYPE_PNG,
            'webp' => IMAGETYPE_WEBP,
            'gif' => IMAGETYPE_GIF,
            default => null,
        };
        $target = $this->temporaryPath();
        try {
            if ($extension === null) {
                throw new \RuntimeException('Unsupported image type.');
            }
            if ($detected === 'gif') {
                // Judged by a pure-PHP block walk before any decoder allocates memory for the frames.
                $gif = GifInspector::inspect($source, self::GIF_MAX_FRAMES);
                if ($gif === null || $gif['frames'] > self::GIF_MAX_FRAMES || $gif['outside']) {
                    throw new \RuntimeException('GIF is malformed, has too many frames or a frame outside its screen.');
                }
            }
            if ($this->imageDriver !== 'gd' && extension_loaded('imagick')) {
                $detected === 'gif'
                    ? $this->stripGifWithImagick($source, $target)
                    : $this->stripWithImagick($source, $target, $extension, (string) $detected);
            } elseif ($detected === 'heic') {
                // GD cannot decode HEIC/HEIF: only Imagick can. The upload is refused instead of stored raw.
                throw new \RuntimeException('HEIC/HEIF needs Imagick.');
            } elseif ($this->imageDriver !== 'imagick' && extension_loaded('gd')) {
                // GD decodes into memory and a fatal out-of-memory error cannot be caught: refuse images it cannot hold.
                $this->assertGdCanDecode($source, $field);
                $this->stripWithGd($source, $target, $extension);
            } else {
                throw new \RuntimeException('No image library available.');
            }
            // The output must be a readable image of the same family, never an empty or truncated file.
            if (filesize($target) === 0 || (@getimagesize($target)[2] ?? null) !== $expectedType) {
                throw new \RuntimeException('Re-encoded image is not valid.');
            }
        } catch (ValidationException $exception) {
            @unlink($target);
            throw $exception;
        } catch (Throwable $exception) {
            @unlink($target);
            report($exception);
            throw ValidationException::withMessages([$field => __('errors.media.image_unprocessable')]);
        }

        return new StrippedMedia($target, $extension);
    }

    public function video(string $source, string $mime, string $field = 'media', ?int $maxDurationSeconds = null): StrippedMedia
    {
        $target = $this->temporaryPath();
        try {
            [$format, $extension, $demuxer] = self::VIDEO_FORMATS[$mime] ?? throw new \RuntimeException('Unsupported video type.');
            $binary = $this->ffmpegBinary() ?? throw new \RuntimeException('ffmpeg is not available.');
            // Keep the first video and first audio stream only: cover art, extra tracks and data tracks (e.g. the
            // QuickTime location track) are dropped with the global, stream and chapter metadata. Streams are copied,
            // so quality is untouched. The input format is pinned (like ffprobe's) instead of auto-detected.
            $command = [
                $binary, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-protocol_whitelist', 'file',
                '-f', $demuxer,
                '-i', $source,
                '-map', '0:v:0', '-map', '0:a:0?',
                '-map_metadata', '-1', '-map_chapters', '-1',
                '-map_metadata:s:v', '-1', '-map_metadata:s:a', '-1',
                '-c', 'copy',
                '-fflags', '+bitexact', '-flags:v', '+bitexact', '-flags:a', '+bitexact',
            ];
            if ($format === 'mp4') {
                array_push($command, '-movflags', '+faststart');
            }
            array_push($command, '-f', $format, $target);

            $process = new Process($command);
            $process->setTimeout(60);
            $process->run();
            if (! $process->isSuccessful() || ! is_file($target) || filesize($target) === 0) {
                throw new \RuntimeException('ffmpeg failed: '.trim($process->getErrorOutput()));
            }
            // The stored file is the remuxed one, so it is the one that must still play and respect the length limit.
            if ($maxDurationSeconds !== null) {
                app(StoryMediaInspector::class)->inspectVideoFile($target, $mime, $maxDurationSeconds);
            }
        } catch (ValidationException $exception) {
            @unlink($target);
            throw $exception;
        } catch (Throwable $exception) {
            @unlink($target);
            report($exception);
            throw ValidationException::withMessages([$field => __('errors.media.video_unprocessable')]);
        }

        return new StrippedMedia($target, $extension);
    }

    private function stripWithImagick(string $source, string $target, string $extension, string $coder): void
    {
        // The coder prefix pins the decoder to the sniffed type: ImageMagick never auto-detects from the content.
        ImageFormatSupport::applyImagickLimits();
        $image = new \Imagick;
        try {
            $image->readImage($coder.':'.$source.'[0]');
            $quality = $extension === 'jpg' ? max(70, min(95, $image->getImageCompressionQuality() ?: 90)) : 90;
            $profile = null;
            try {
                $profile = $image->getImageProfile('icc');
            } catch (\ImagickException) {
                // No colour profile: nothing to keep.
            }
            $this->applyImagickOrientation($image);
            $image->stripImage();
            if (is_string($profile) && $profile !== '') {
                try {
                    // The colour profile carries no location data; keeping it avoids dull wide-gamut photos.
                    $image->profileImage('icc', $profile);
                } catch (\ImagickException) {
                    // Colours fall back to sRGB.
                }
            }
            $format = ['jpg' => 'jpeg', 'png' => 'png', 'webp' => 'webp', 'gif' => 'gif'][$extension];
            $image->setImageFormat($format);
            $image->setImageCompressionQuality($quality);
            if (! $image->writeImage($format.':'.$target)) {
                throw new \RuntimeException('Imagick could not write the image.');
            }
        } finally {
            $image->clear();
        }
    }

    /**
     * Animated GIFs keep every frame: frames are coalesced, stripped of comments/profiles one by one and written back
     * with the loop count. A GIF with more than GIF_MAX_FRAMES frames, or a frame outside its logical screen, is
     * refused; one whose frames x screen size would hold too many pixels falls back to its first frame.
     */
    private function stripGifWithImagick(string $source, string $target): void
    {
        ImageFormatSupport::applyImagickLimits();
        // The logical screen is what coalescing expands every frame to, so it (not the last frame) sizes the budget.
        $screen = @getimagesize($source);
        if ($screen === false || $screen[0] < 1 || $screen[1] < 1) {
            throw new \RuntimeException('GIF has no readable screen size.');
        }
        [$screenWidth, $screenHeight] = $screen;

        $probe = new \Imagick;
        try {
            $probe->pingImage('gif:'.$source.'[0-'.(self::GIF_MAX_FRAMES - 1).']');
            $count = $probe->getNumberImages();
            if ($count > self::GIF_MAX_FRAMES) {
                throw new \RuntimeException('GIF has too many frames.');
            }
            for ($index = 0; $index < $count; $index++) {
                $probe->setIteratorIndex($index);
                $page = $probe->getImagePage();
                $x = (int) $page['x'];
                $y = (int) $page['y'];
                if ($x < 0 || $y < 0 || $x + $probe->getImageWidth() > $screenWidth || $y + $probe->getImageHeight() > $screenHeight) {
                    throw new \RuntimeException('GIF frame is larger than its screen.');
                }
            }
        } finally {
            $probe->clear();
        }
        if ($count * $screenWidth * $screenHeight > self::GIF_MAX_ANIMATION_PIXELS) {
            $this->stripWithImagick($source, $target, 'gif', 'gif');

            return;
        }

        $image = new \Imagick;
        $frames = null;
        try {
            $image->readImage('gif:'.$source.'[0-'.(self::GIF_MAX_FRAMES - 1).']');
            // The full decode can find frames that the ping (and the block walker) did not see, for example a frame
            // descriptor hidden in the leftover bytes of a data block. Refuse the file unless the decode matches the
            // checked frame list exactly, and re-check every decoded frame before coalescing.
            if ($image->getNumberImages() !== $count) {
                throw new \RuntimeException('GIF decodes to a different number of frames.');
            }
            for ($index = 0; $index < $count; $index++) {
                $image->setIteratorIndex($index);
                $page = $image->getImagePage();
                $x = (int) $page['x'];
                $y = (int) $page['y'];
                if ($x < 0 || $y < 0 || $x + $image->getImageWidth() > $screenWidth || $y + $image->getImageHeight() > $screenHeight) {
                    throw new \RuntimeException('GIF frame is larger than its screen.');
                }
            }
            $image->setFirstIterator();
            $iterations = $image->getImageIterations();
            $frames = $image->coalesceImages();
            foreach ($frames as $frame) {
                $frame->stripImage();
                try {
                    $frame->deleteImageProperty('comment');
                } catch (\ImagickException) {
                    // No comment block on this frame.
                }
                // Every coalesced frame is a full canvas: clear it before the next one so transparent pixels never
                // show the previous frame (no ghost trails). The delay of each frame is kept.
                $frame->setImageDispose(2) /* DISPOSE_BACKGROUND */;
                $frame->setImageIterations($iterations);
            }
            $frames->setFirstIterator();
            $frames->setImageFormat('gif');
            if (! $frames->writeImages('gif:'.$target, true)) {
                throw new \RuntimeException('Imagick could not write the GIF.');
            }
        } finally {
            $image->clear();
            $frames?->clear();
        }
    }

    private function stripWithGd(string $source, string $target, string $extension): void
    {
        $contents = file_get_contents($source);
        $image = $contents === false ? false : @imagecreatefromstring($contents);
        if ($image === false) {
            throw new \RuntimeException('GD could not decode the image.');
        }
        try {
            if ($extension === 'jpg' && function_exists('exif_read_data')) {
                $orientation = (int) (@exif_read_data($source)['Orientation'] ?? 1);
                $image = $this->orient($image, $orientation);
            }
            $written = match ($extension) {
                'jpg' => imagejpeg($image, $target, 90),
                'png' => imagealphablending($image, false) && imagesavealpha($image, true) && imagepng($image, $target),
                'webp' => function_exists('imagewebp') && imagewebp($image, $target, 90),
                'gif' => imagegif($image, $target), // GD keeps only the first frame of an animation.
            };
            if (! $written) {
                throw new \RuntimeException('GD could not write the image.');
            }
        } finally {
            unset($image);
        }
    }

    private function orient(\GdImage $image, int $orientation): \GdImage
    {
        // EXIF orientation 2-8; flips happen before the (counter-clockwise) rotation.
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }

    private function applyImagickOrientation(\Imagick $image): void
    {
        if (method_exists($image, 'autoOrient')) {
            $image->autoOrient();

            return;
        }
        $orientation = $image->getImageOrientation();
        if (in_array($orientation, [\Imagick::ORIENTATION_TOPRIGHT, \Imagick::ORIENTATION_LEFTTOP, \Imagick::ORIENTATION_RIGHTBOTTOM], true)) {
            $image->flopImage();
        } elseif ($orientation === \Imagick::ORIENTATION_BOTTOMLEFT) {
            $image->flipImage();
        }
        $degrees = match ($orientation) {
            \Imagick::ORIENTATION_BOTTOMRIGHT => 180,
            \Imagick::ORIENTATION_RIGHTTOP, \Imagick::ORIENTATION_RIGHTBOTTOM => 90,
            \Imagick::ORIENTATION_LEFTTOP, \Imagick::ORIENTATION_LEFTBOTTOM => 270,
            default => 0,
        };
        if ($degrees !== 0) {
            $image->rotateImage(new \ImagickPixel('none'), $degrees);
        }
        $image->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
    }

    protected function ffmpegBinary(): ?string
    {
        $configured = config('stories.ffmpeg_binary');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        // Next to a configured ffprobe (the usual install layout) when that path is absolute, otherwise anywhere on
        // PATH. A relative ffprobe setting must never resolve ffmpeg against the working directory.
        $probe = config('stories.ffprobe_binary');
        if (is_string($probe) && $this->isAbsolutePath($probe)) {
            // Windows only runs files with an executable extension, so the sibling there is ffmpeg.exe.
            $sibling = dirname($probe).DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'ffmpeg.exe' : 'ffmpeg');
            if (is_executable($sibling)) {
                return $sibling;
            }
        }

        return (new ExecutableFinder)->find('ffmpeg');
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('~\A[A-Za-z]:[\\\\/]~', $path) === 1;
    }

    /** Bytes PHP can still allocate, or null when memory_limit is unlimited. */
    protected function availableMemory(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return null;
        }
        $bytes = (int) $limit;
        $bytes *= match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return $bytes <= 0 ? null : max(0, $bytes - memory_get_usage(true));
    }

    private function assertGdCanDecode(string $source, string $field): void
    {
        $size = @getimagesize($source);
        $available = $this->availableMemory();
        if ($size === false || $available === null) {
            return;
        }
        // RGBA buffer at 4 bytes per pixel, twice because an EXIF rotation allocates a second copy, plus the raw
        // file bytes held while decoding and some headroom.
        $needed = ($size[0] * $size[1] * 4 * 2) + (int) @filesize($source) + self::GD_MEMORY_HEADROOM_BYTES;
        if ($needed > $available) {
            throw ValidationException::withMessages([$field => __('errors.media.image_too_large')]);
        }
    }

    private function temporaryPath(): string
    {
        // tempnam() creates the file atomically with mode 0600. On Windows it keeps only 3 prefix characters
        // (luvXXXX.tmp), which the hourly `luvzy-media-*` prune never matches, so Windows names the file explicitly.
        // Mode 'x' is O_CREAT|O_EXCL, so an existing file is never reused.
        $directory = rtrim(sys_get_temp_dir(), '/\\');
        $path = PHP_OS_FAMILY === 'Windows' ? false : tempnam($directory, 'luvzy-media-');
        for ($attempt = 0; PHP_OS_FAMILY === 'Windows' && $attempt < 3 && $path === false; $attempt++) {
            $candidate = $directory.DIRECTORY_SEPARATOR.'luvzy-media-'.bin2hex(random_bytes(8));
            $handle = @fopen($candidate, 'x');
            if ($handle !== false) {
                fclose($handle);
                @chmod($candidate, 0600); // 0600 on POSIX, set before any media bytes are written; on Windows chmod only toggles the read-only attribute and the file inherits the temp folder ACL, as GetTempFileName did
                $path = $candidate;
            }
        }
        if ($path === false) {
            throw ValidationException::withMessages(['media' => __('errors.media.upload_failed')]);
        }
        // try/catch cleanup cannot run after a fatal error (e.g. out of memory), so shutdown removes leftovers too.
        self::$temporaryPaths[] = $path;
        if (! self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function (): void {
                foreach (self::$temporaryPaths as $leftover) {
                    if (is_file($leftover)) {
                        @unlink($leftover);
                    }
                }
            });
        }

        return $path;
    }
}
