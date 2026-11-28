<?php

declare(strict_types=1);

namespace App\Services\Localization;

/** Compatibility for already executed migrations that called this class. Runtime translation caching is removed. */
final class LocalizationCache
{
    public function flush(): void {}

    public function flushAfterCommit(): void {}
}
