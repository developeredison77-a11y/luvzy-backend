<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Models\PaymentAlert;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Deduplicated operator alerts for Google Play billing. Never carries a purchase token. A problem raising an alert is
 * reported and swallowed: an alert must never change the outcome of a purchase or a sweep.
 */
final class PlayAlerts
{
    public const API_AUTH = 'play_api_auth';

    public const ORDER_CLOSED = 'play_order_closed';

    public const VOID_SWEEP_FAILED = 'play_void_sweep_failed';

    public const MISMATCH = 'play_mismatch';

    public const VOID_UNMATCHED = 'play_void_unmatched';

    /** Minutes within which repeated mismatches of one member fold into one alert. */
    private const MISMATCH_WINDOW_MINUTES = 60;

    private const VOID_UNMATCHED_WINDOW_MINUTES = 1440;

    /**
     * One open or acknowledged alert per rule and purchase (per rule alone when there is no purchase).
     * Returns whether a new alert was created.
     */
    public static function raiseOnce(string $rule, ?int $userId = null, ?int $purchaseId = null): bool
    {
        try {
            $exists = PaymentAlert::query()
                ->where('rule', $rule)
                ->when($purchaseId !== null, fn ($q) => $q->where('coin_purchase_id', $purchaseId), fn ($q) => $q->whereNull('coin_purchase_id'))
                ->whereIn('status', [PaymentAlert::OPEN, PaymentAlert::ACKNOWLEDGED])
                ->exists();
            if ($exists) {
                return false;
            }
            PaymentAlert::query()->create([
                'user_id' => $userId, 'coin_purchase_id' => $purchaseId, 'rule' => $rule, 'count' => 1,
                'window_minutes' => 60, 'status' => PaymentAlert::OPEN, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /** One alert per member per 60 minutes for real identity or product mismatches; later ones raise its count. */
    public static function mismatch(int $userId, ?int $purchaseId): void
    {
        try {
            $recent = PaymentAlert::query()
                ->where('rule', self::MISMATCH)
                ->where('user_id', $userId)
                ->whereIn('status', [PaymentAlert::OPEN, PaymentAlert::ACKNOWLEDGED]) // A resolved alert must not swallow a new one.
                ->where('last_seen_at', '>=', now()->subMinutes(self::MISMATCH_WINDOW_MINUTES))
                ->orderByDesc('id')
                ->first();
            if ($recent !== null) {
                $recent->forceFill(['count' => (int) $recent->count + 1, 'last_seen_at' => now()])->save();

                return;
            }
            PaymentAlert::query()->create([
                'user_id' => $userId, 'coin_purchase_id' => $purchaseId, 'rule' => self::MISMATCH, 'count' => 1,
                'window_minutes' => self::MISMATCH_WINDOW_MINUTES, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Days one unmatched void is remembered: Google returns each void on every daily sweep for up to 30 days. */
    private const VOID_UNMATCHED_SEEN_DAYS = 31;

    /**
     * One alert for Google Play voids with no matching local purchase; each new void raises its count once.
     * $voidKey identifies the void (order id, or a hash of the token); it is stored only as a sha256 hash, so a
     * void seen by an earlier sweep is not counted again, and does not reopen a resolved alert.
     */
    public static function unmatchedVoid(string $voidKey = ''): void
    {
        $cacheKey = $voidKey !== '' ? 'play_void_unmatched:'.hash('sha256', $voidKey) : null;
        try {
            if ($cacheKey !== null && ! self::firstSightingOfVoid($cacheKey)) {
                return;
            }
            $recent = PaymentAlert::query()
                ->where('rule', self::VOID_UNMATCHED)
                ->whereNull('user_id')
                ->whereNull('coin_purchase_id')
                ->whereIn('status', [PaymentAlert::OPEN, PaymentAlert::ACKNOWLEDGED]) // A resolved alert must not swallow a new one.
                ->orderByDesc('id')
                ->first();
            if ($recent !== null) {
                $recent->forceFill(['count' => (int) $recent->count + 1, 'last_seen_at' => now()])->save();

                return;
            }
            PaymentAlert::query()->create([
                'user_id' => null, 'coin_purchase_id' => null, 'rule' => self::VOID_UNMATCHED, 'count' => 1,
                'window_minutes' => self::VOID_UNMATCHED_WINDOW_MINUTES, 'status' => PaymentAlert::OPEN,
                'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
            // The alert was not written: let the next sweep count this void again.
            if ($cacheKey !== null) {
                try {
                    Cache::forget($cacheKey);
                } catch (Throwable) {
                    // Nothing more to do; the void stays logged.
                }
            }
        }
    }

    /** True the first time this void is seen in the window. If the cache fails, the void counts as new (never hidden). */
    private static function firstSightingOfVoid(string $cacheKey): bool
    {
        try {
            return Cache::add($cacheKey, 1, now()->addDays(self::VOID_UNMATCHED_SEEN_DAYS));
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }
    }
}
