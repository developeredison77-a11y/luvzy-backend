<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Media\ImageFormatSupport;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/** Replaces Laravel's `dimensions` rule, which reads only what getimagesize understands (not HEIC). */
final class MaxImageDimensions implements ValidationRule
{
    public function __construct(private readonly int $maxWidth, private readonly int $maxHeight) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $size = $value instanceof UploadedFile && $value->isValid()
            ? app(ImageFormatSupport::class)->dimensions($value->getPathname())
            : null;
        if ($size === null || $size[0] > $this->maxWidth || $size[1] > $this->maxHeight) {
            $fail('validation.dimensions')->translate();
        }
    }
}
