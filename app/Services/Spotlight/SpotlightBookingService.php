<?php

declare(strict_types=1);

namespace App\Services\Spotlight;

use App\Models\AdminUser;
use App\Models\SpotlightBooking;
use App\Models\SpotlightSetting;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SpotlightBookingService
{
    public function __construct(private readonly MemberWalletService $wallets) {}

    /** @param list<string> $dates */
    public function book(User $user, array $dates, string $idempotencyKey): SpotlightBooking
    {
        $dates = array_values(array_unique($dates));
        sort($dates);

        try {
            return DB::transaction(function () use ($user, $dates, $idempotencyKey): SpotlightBooking {
                $existing = SpotlightBooking::query()->where('user_id', $user->getKey())->where('idempotency_key', $idempotencyKey)->with('dates')->first();
                if ($existing) {
                    return $this->assertReplayMatches($existing, $dates);
                }

                $setting = $this->settings();
                $category = $this->eligibleCategory($user);
                $this->validateDateWindow($dates, $setting);
                [$package, $coins, $snapshot] = $this->price($dates, $setting);

                foreach ($dates as $date) {
                    DB::table('spotlight_slots')->insertOrIgnore([
                        'spotlight_date' => $date, 'gender_category' => $category, 'status' => 'available',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $slots = DB::table('spotlight_slots')->where('gender_category', $category)->whereIn('spotlight_date', $dates)
                    ->orderBy('spotlight_date')->lockForUpdate()->get();
                if ($slots->count() !== count($dates)) {
                    throw ValidationException::withMessages(['dates' => __('errors.spotlight.availability_changed')]);
                }
                foreach ($slots as $slot) {
                    if ($slot->status !== 'available') {
                        throw ValidationException::withMessages(['dates' => __('errors.spotlight.dates_unavailable')]);
                    }
                }

                $wallet = $this->wallets->coinWallet($user, lock: true);
                if (! $wallet->is_active) {
                    throw ValidationException::withMessages(['wallet' => __('errors.spotlight.wallet_required')]);
                }
                if (app(EarningsHoldService::class)->spendingPaused($user)) {
                    throw ValidationException::withMessages(['wallet' => __('errors.wallet.spending_paused')]);
                }
                if ($wallet->balance_units < $coins) {
                    throw ValidationException::withMessages(['coins' => __('errors.spotlight.not_enough_coins', ['required' => $coins, 'balance' => $wallet->balance_units, 'missing' => $coins - $wallet->balance_units])]);
                }

                $reference = 'SP'.Str::upper(Str::random(20));
                $ledgerKey = 'spotlight:debit:'.hash('sha256', $user->getKey().':'.$idempotencyKey);
                $booking = SpotlightBooking::query()->create([
                    'reference' => $reference, 'user_id' => $user->getKey(), 'user_name_snapshot' => $user->name,
                    'gender_category' => $category, 'idempotency_key' => $idempotencyKey, 'package_code' => $package,
                    'day_count' => count($dates), 'coins_charged' => $coins, 'pricing_snapshot' => $snapshot,
                    'debit_ledger_key' => $ledgerKey,
                ]);
                foreach ($dates as $date) {
                    $booking->dates()->create(['spotlight_date' => $date]);
                }
                $balance = (int) $wallet->balance_units;
                $nextBalance = $balance - $coins;
                $wallet->forceFill(['balance_units' => $nextBalance])->save();
                WalletLedgerEntry::query()->create([
                    'wallet_account_id' => $wallet->getKey(), 'direction' => 'debit', 'units' => $coins,
                    'balance_after' => $nextBalance, 'idempotency_key' => $ledgerKey,
                    'reference_type' => 'spotlight_booking', 'reference_id' => (string) $booking->getKey(),
                    'reason' => 'Featured Spotlight booking '.$reference,
                ]);
                DB::table('spotlight_slots')->where('gender_category', $category)->whereIn('spotlight_date', $dates)->update([
                    'status' => 'reserved', 'booking_id' => $booking->getKey(), 'updated_at' => now(),
                ]);

                return $booking->load('dates');
            }, 3);
        } catch (QueryException $error) {
            $replay = SpotlightBooking::query()->where('user_id', $user->getKey())->where('idempotency_key', $idempotencyKey)->with('dates')->first();
            if ($replay) {
                return $this->assertReplayMatches($replay, $dates);
            }
            throw $error;
        }
    }

    public function cancel(SpotlightBooking $booking, AdminUser $actor, string $reason): SpotlightBooking
    {
        return DB::transaction(function () use ($booking, $actor, $reason): SpotlightBooking {
            $locked = SpotlightBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            if ($locked->status === 'cancelled' && $locked->payment_status === 'refunded') {
                return $locked->load('dates');
            }
            if ($locked->status !== 'confirmed') {
                throw ValidationException::withMessages(['booking' => 'Only confirmed bookings can be cancelled.']);
            }

            $debit = WalletLedgerEntry::query()->where('idempotency_key', $locked->debit_ledger_key)->firstOrFail();
            $wallet = WalletAccount::query()->whereKey($debit->wallet_account_id)->lockForUpdate()->first();
            if (! $wallet) {
                throw ValidationException::withMessages(['wallet' => 'The original coin wallet is unavailable; refund requires finance review.']);
            }
            $firstDate = $locked->dates()->min('spotlight_date');
            if ($firstDate <= now($this->settings()->timezone ?: 'UTC')->toDateString()) {
                throw ValidationException::withMessages(['booking' => 'A booking cannot be refunded after its first placement date has started.']);
            }
            $refundKey = 'spotlight:booking:'.$locked->getKey().':refund';
            $oldBalance = (int) $wallet->balance_units;
            if ($oldBalance > PHP_INT_MAX - $locked->coins_charged) {
                throw ValidationException::withMessages(['refund' => 'Refund exceeds the supported wallet balance.']);
            }
            $newBalance = $oldBalance + $locked->coins_charged;
            $wallet->forceFill(['balance_units' => $newBalance])->save();
            WalletLedgerEntry::query()->create([
                'wallet_account_id' => $wallet->getKey(), 'direction' => 'credit', 'units' => $locked->coins_charged,
                'balance_after' => $newBalance, 'idempotency_key' => $refundKey, 'reference_type' => 'spotlight_refund',
                'reference_id' => (string) $locked->getKey(), 'admin_user_id' => $actor->getKey(),
                'reason' => 'Refund for cancelled Spotlight booking '.$locked->reference,
            ]);
            $locked->forceFill([
                'status' => 'cancelled', 'payment_status' => 'refunded', 'refund_ledger_key' => $refundKey,
                'cancelled_by_admin_id' => $actor->getKey(), 'cancellation_reason' => $reason, 'cancelled_at' => now(),
            ])->save();
            DB::table('spotlight_slots')->where('booking_id', $locked->getKey())->where('status', 'reserved')->update([
                'status' => 'available', 'booking_id' => null, 'updated_at' => now(),
            ]);
            DB::table('spotlight_admin_events')->insert([
                'admin_user_id' => $actor->getKey(), 'booking_id' => $locked->getKey(), 'event_type' => 'cancel_refund',
                'reason' => $reason, 'details' => json_encode(['coins_refunded' => $locked->coins_charged, 'ledger_key' => $refundKey]), 'created_at' => now(),
            ]);

            return $locked->load('dates');
        }, 3);
    }

    public function settings(): SpotlightSetting
    {
        return SpotlightSetting::query()->findOrFail(1);
    }

    public function eligibleCategory(User $user): string
    {
        $user->loadMissing('profile');
        $category = $user->profile?->account_type;
        if (! in_array($category, ['boy', 'girl'], true) || $user->status !== 'active' || ! $user->is_verified
            || ! $user->meetsAgeRule()
            || trim((string) $user->profile->city) === '' || ($user->is_paid_host && ! $user->hostCallPlan()->exists())) {
            throw ValidationException::withMessages(['profile' => __('errors.spotlight.profile_not_eligible')]);
        }

        return $category;
    }

    /** @param list<string> $dates */
    public function price(array $dates, SpotlightSetting $settings): array
    {
        $pricing = $settings->pricing ?? [];
        $count = count($dates);
        $consecutive = true;
        for ($i = 1; $i < $count; $i++) {
            if (Carbon::parse($dates[$i - 1], 'UTC')->addDay()->toDateString() !== $dates[$i]) {
                $consecutive = false;
            }
        }
        $package = $count === 1 ? 'one_day' : ($consecutive && $count === 3 ? 'three_day' : ($consecutive && $count === 7 ? 'seven_day' : 'custom'));
        $coins = $package === 'custom' ? (int) ($pricing['custom_per_day'] ?? 0) * $count : (int) ($pricing[$package] ?? 0);
        if ($coins <= 0) {
            throw ValidationException::withMessages(['dates' => __('errors.spotlight.pricing_not_configured')]);
        }
        $dailyRate = (int) ($package === 'custom' ? ($pricing['custom_per_day'] ?? 0) : ($pricing['one_day'] ?? 0));
        $discount = max(0, ($dailyRate * $count) - $coins);

        return [$package, $coins, ['package' => $package, 'coins' => $coins, 'daily_rate' => $dailyRate, 'discount_coins' => $discount, 'dates' => $dates, 'pricing' => $pricing, 'settings_updated_at' => $settings->updated_at?->toIso8601String()]];
    }

    /** @param list<string> $dates */
    private function validateDateWindow(array $dates, SpotlightSetting $settings): void
    {
        if (! $settings->enabled || ! $settings->visible) {
            throw ValidationException::withMessages(['spotlight' => __('errors.spotlight.not_accepting_bookings')]);
        }
        if (count($dates) < $settings->minimum_days || count($dates) > $settings->maximum_days) {
            throw ValidationException::withMessages(['dates' => __('errors.spotlight.duration_out_of_range')]);
        }
        $timezone = $settings->timezone ?: 'UTC';
        $today = now($timezone)->toDateString();
        $lastDate = now($timezone)->addDays($settings->advance_days)->toDateString();
        foreach ($dates as $date) {
            $parsed = Carbon::createFromFormat('!Y-m-d', $date, 'UTC');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! $parsed || $parsed->toDateString() !== $date || $date < $today || $date > $lastDate) {
                throw ValidationException::withMessages(['dates' => __('errors.spotlight.invalid_dates')]);
            }
        }
    }

    /** @param list<string> $dates */
    private function assertReplayMatches(SpotlightBooking $booking, array $dates): SpotlightBooking
    {
        if ($booking->dates->pluck('spotlight_date')->map(fn ($date) => $date->toDateString())->all() !== $dates) {
            throw ValidationException::withMessages(['idempotency_key' => __('errors.spotlight.idempotency_key_reused')]);
        }

        return $booking;
    }
}
