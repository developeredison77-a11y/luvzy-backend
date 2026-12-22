<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\UserRiskSignal;
use App\Support\IpPrefix;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps keyed hashes of sign-up and payment attributes so two accounts can be compared without storing the values.
 * Raw values are normalised, hashed and dropped: they are never stored, logged or returned.
 */
final class UserRiskSignalRecorder
{
    public const MAX_DEVICE_SIGNALS = 10;

    public const MAX_SIGNALS_PER_KIND = 20;

    /** The first-seen device rows that are never pruned. */
    public const KEEP_OLDEST_DEVICES = 3;

    /** Device rows shared with another account that survive pruning, on top of the kept oldest and newest. */
    public const MAX_SHARED_DEVICES = 40;

    /** Never throws: a signal problem must not affect sign-up, device registration or payments. */
    public function record(int $userId, string $kind, string $raw, ?int $purchaseId = null): void
    {
        try {
            $hash = self::fingerprint($kind, $raw);
            if ($hash === null || $userId < 1) {
                return;
            }
            $now = now();
            UserRiskSignal::query()->upsert(
                [[
                    'user_id' => $userId, 'kind' => $kind, 'value_hmac' => $hash,
                    'coin_purchase_id' => $purchaseId, 'first_seen_at' => $now, 'last_seen_at' => $now,
                ]],
                ['user_id', 'kind', 'value_hmac'],
                ['last_seen_at'],
            );
            $this->prune($userId, $kind);
        } catch (Throwable $exception) {
            Log::warning('A risk signal could not be recorded.', ['kind' => $kind, 'error' => $exception::class]);
        }
    }

    /**
     * Bounds the rows one member can create (a client can send endless device ids). Device rows keep the first-seen
     * evidence: the oldest rows and the most recent rows stay, and so does any row whose hash another account also has
     * (a link between accounts is the very thing the table exists to find). Shared rows are bounded too, oldest first.
     */
    private function prune(int $userId, string $kind): void
    {
        if ($kind !== UserRiskSignal::DEVICE) {
            $stale = UserRiskSignal::query()->where('user_id', $userId)->where('kind', $kind)
                ->orderByDesc('last_seen_at')->orderByDesc('id')->skip(self::MAX_SIGNALS_PER_KIND)->take(PHP_INT_MAX)->pluck('id');
            if ($stale->isNotEmpty()) {
                UserRiskSignal::query()->whereKey($stale->all())->delete();
            }

            return;
        }

        $rows = UserRiskSignal::query()->where('user_id', $userId)->where('kind', $kind)->get(['id', 'value_hmac', 'first_seen_at', 'last_seen_at']);
        if ($rows->count() <= self::MAX_DEVICE_SIGNALS + self::KEEP_OLDEST_DEVICES) {
            return;
        }
        $keep = $rows->sortBy([['first_seen_at', 'asc'], ['id', 'asc']])->take(self::KEEP_OLDEST_DEVICES)->pluck('id')->all();
        $newest = $rows->sortBy([['last_seen_at', 'desc'], ['id', 'desc']])->values();
        $keep = array_merge($keep, $newest->take(self::MAX_DEVICE_SIGNALS)->pluck('id')->all());
        $rest = $newest->reject(static fn ($row): bool => in_array($row->id, $keep, true))->values();
        if ($rest->isNotEmpty()) {
            $shared = UserRiskSignal::query()->where('kind', $kind)->where('user_id', '<>', $userId)->whereIn('value_hmac', $rest->pluck('value_hmac')->all())->distinct()->pluck('value_hmac')->flip();
            // Oldest first: the first evidence of a link survives, fresh shared ids cannot push it out.
            $sharedRows = $rest->filter(static fn ($row): bool => $shared->has($row->value_hmac))->sortBy([['first_seen_at', 'asc'], ['id', 'asc']])->values();
            $protected = $sharedRows->take(self::MAX_SHARED_DEVICES)->pluck('id')->all();
            $keep = array_merge($keep, $protected);
            if ($sharedRows->count() > self::MAX_SHARED_DEVICES) {
                Log::info('Shared device risk signals were pruned.', ['user_id' => $userId, 'pruned' => $sharedRows->count() - self::MAX_SHARED_DEVICES, 'kept' => self::MAX_SHARED_DEVICES]);
            }
        }
        $stale = $rows->pluck('id')->diff($keep)->values();
        if ($stale->isNotEmpty()) {
            UserRiskSignal::query()->whereKey($stale->all())->delete();
        }
    }

    /** HMAC of the normalised value, or null when the value is empty or invalid for this kind. */
    public static function fingerprint(string $kind, string $raw): ?string
    {
        $normalized = self::normalize($kind, $raw);
        if ($normalized === null) {
            return null;
        }

        return hash_hmac('sha256', $kind.'|'.$normalized, (string) config('referrals.signal_key'));
    }

    private static function normalize(string $kind, string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $value = match ($kind) {
            UserRiskSignal::SIGNUP_IP => IpPrefix::of($raw),
            UserRiskSignal::DEVICE => $raw,
            UserRiskSignal::PAY_VPA, UserRiskSignal::PAY_EMAIL => mb_strtolower($raw),
            UserRiskSignal::PAY_CONTACT => self::phoneDigits($raw),
            default => null,
        };

        return $value === null || $value === '' ? null : $value;
    }

    /** Last 10 digits, so "+91 98765 43210", "09876543210" and "9876543210" are the same number. */
    private static function phoneDigits(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) < 7) {
            return null;
        }

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }
}
