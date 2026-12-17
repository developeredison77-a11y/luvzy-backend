<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

final readonly class SyncResult
{
    /**
     * @param  'succeeded'|'partial'  $status
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $statePatch
     */
    public function __construct(
        public string $status = 'succeeded',
        public ?string $windowFrom = null,
        public ?string $windowTo = null,
        public int $recordsFetched = 0,
        public int $apiCalls = 0,
        public int $snapshotsWritten = 0,
        public array $meta = [],
        public array $statePatch = [],
    ) {}
}
