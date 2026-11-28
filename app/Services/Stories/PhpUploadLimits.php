<?php

declare(strict_types=1);

namespace App\Services\Stories;

/**
 * Reads the PHP runtime limits that cap a single upload request. Kept separate (and non-final) so tests can
 * substitute fixed values instead of depending on the php.ini of the machine running them.
 */
class PhpUploadLimits
{
    /** Largest single file PHP accepts, in bytes; null when PHP imposes no limit. */
    public function uploadMaxFilesizeBytes(): ?int
    {
        return $this->parse(ini_get('upload_max_filesize'));
    }

    /** Largest whole request body PHP accepts, in bytes; null when PHP imposes no limit. */
    public function postMaxSizeBytes(): ?int
    {
        return $this->parse(ini_get('post_max_size'));
    }

    /** Parses php.ini shorthand (2M, 8M, 1G, 512K, 1024); 0, -1 and unreadable values mean "unlimited". */
    public function parse(string|false|null $value): ?int
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || ! preg_match('/^(-?\d+)\s*([kmg])?[bi]*$/i', $value, $matches)) {
            return null;
        }
        $number = (int) $matches[1];
        if ($number <= 0) {
            return null;
        }
        $multiplier = match (strtolower($matches[2] ?? '')) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };

        // Absurd values (99999999999G) would overflow into a float; anything that large is effectively unlimited.
        if ($number > intdiv(PHP_INT_MAX, $multiplier)) {
            return PHP_INT_MAX;
        }

        return $number * $multiplier;
    }
}
