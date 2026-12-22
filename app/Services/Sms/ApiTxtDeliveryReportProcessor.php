<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsSendLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies APITxT delivery reports to rows that already exist. A report never creates a row, never moves a terminal
 * status (delivered, failed) back to unknown, and replaces one terminal status with another only when it is newer.
 */
final class ApiTxtDeliveryReportProcessor
{
    private const DELIVERED = ['delivered', 'delivrd', 'success', 'successful'];

    private const FAILED = ['failed', 'undelivered', 'undeliv', 'rejected', 'rejectd', 'deleted', 'expired', 'blocked', 'dnd', 'error'];

    /** Interim SMPP states: the message is still in flight, so the row stays pending until a final report arrives. */
    private const INTERIM = ['accepted', 'acceptd', 'enroute', 'submitted', 'pending', 'buffered', 'queued'];

    /** The provider reports local time (India). */
    private const REPORT_TIMEZONE = 'Asia/Kolkata';

    /**
     * @param  list<array{requestId: string, report: list<array<string, mixed>>}>  $items
     * @return array{updated: int, ignored: int}
     */
    public function process(array $items): array
    {
        $updated = 0;
        $ignored = 0;
        foreach ($items as $item) {
            $changed = false;
            foreach ($item['report'] as $report) {
                $changed = $this->apply($item['requestId'], $report) || $changed;
            }
            $changed ? $updated++ : $ignored++;
        }

        return ['updated' => $updated, 'ignored' => $ignored];
    }

    /** delivered | failed | pending (interim) | unknown */
    public function classify(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if (in_array($raw, self::DELIVERED, true)) {
            return 'delivered';
        }

        if (in_array($raw, self::FAILED, true)) {
            return 'failed';
        }

        return in_array($raw, self::INTERIM, true) ? 'pending' : 'unknown';
    }

    /** @param  array<string, mixed>  $report */
    private function apply(string $requestId, array $report): bool
    {
        $raw = $this->text($report['status'] ?? null, 40);
        $class = $this->classify($raw ?? '');
        $reportedAt = $this->date($report['date'] ?? null);

        return DB::transaction(function () use ($requestId, $report, $raw, $class, $reportedAt): bool {
            $row = SmsSendLog::query()
                ->where('provider', 'apitxt')->where('request_id', $requestId)->where('status', 'sent')
                ->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }

            $current = (string) $row->delivery_status;
            if ($class === 'pending' && $current !== 'pending') {
                return false; // An interim report never moves a row out of unknown, delivered or failed.
            }
            $terminal = in_array($current, ['delivered', 'failed'], true);
            if ($terminal && $class === 'unknown') {
                return false;
            }
            if ($terminal) {
                $known = $row->delivery_reported_at;
                if ($reportedAt === null || ($known !== null && $reportedAt->lessThanOrEqualTo($known))) {
                    return false;
                }
            } elseif ($current === 'unknown' && $class === 'unknown') {
                $known = $row->delivery_reported_at;
                if ($reportedAt !== null && $known !== null && $reportedAt->lessThan($known)) {
                    return false;
                }
            }

            $row->forceFill([
                'delivery_status' => $class,
                'delivery_raw_status' => $raw,
                'delivery_description' => $this->text($report['desc'] ?? null, 200),
                'delivery_failed_reason' => $this->text($report['failedReason'] ?? null, 200),
                'delivery_reported_at' => $reportedAt,
                'delivery_received_at' => now(),
            ])->save();

            return true;
        });
    }

    /** Trimmed, control characters removed, long digit runs masked (they could be phone numbers), cut to the column size. */
    private function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value) ?? '';
        $text = trim(preg_replace('/\d{6,}/', '[digits]', $text) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 40) {
            return null;
        }
        try {
            return CarbonImmutable::parse(trim($value), self::REPORT_TIMEZONE)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
