<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Http\File;

/** A metadata-free temporary copy of an uploaded file. Call discard() once it has been stored. */
final class StrippedMedia
{
    public function __construct(public readonly string $path, public readonly string $extension) {}

    public function size(): int
    {
        return (int) filesize($this->path);
    }

    public function file(): File
    {
        return new File($this->path);
    }

    public function discard(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
