<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

/** Builds the Metric array of the frontend contract. A metric that cannot be known carries a null value and a reason. */
final class Metric
{
    public const SOURCES = ['provider', 'app', 'config', 'estimate', 'billed'];

    public const KINDS = ['revenue', 'expense', 'usage', 'activity', 'balance', 'rate'];

    /** @return array{key: string, label: string, value: int|float|null, unit: string, source: string, kind: string, note: string|null, unavailableReason: string|null} */
    public static function make(
        string $key,
        string $label,
        int|float|null $value,
        string $unit,
        string $source,
        string $kind,
        ?string $note = null,
        ?string $unavailableReason = null,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'unit' => $unit,
            'source' => $source,
            'kind' => $kind,
            'note' => $note,
            'unavailableReason' => $unavailableReason,
        ];
    }
}
