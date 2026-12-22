<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\Referral;
use App\Models\User;
use App\Models\UserRiskSignal;

/**
 * Compares a referred member with his referrer through hashed signals only. Strong signals (same device, UPI id,
 * payer contact or email, or a payer contact equal to the referrer's own phone) point at self-referral; weak ones
 * (same sign-up network, a cluster of friends sharing a signal) are only flagged. Never blocks anything by itself.
 */
final class ReferralRiskAssessor
{
    public const SHARED_DEVICE = 'shared_device';

    public const SHARED_UPI = 'shared_upi';

    public const SHARED_PAYMENT_CONTACT = 'shared_payment_contact';

    public const SHARED_PAYMENT_EMAIL = 'shared_payment_email';

    public const PAYER_CONTACT_IS_REFERRER_PHONE = 'payer_contact_is_referrer_phone';

    public const SHARED_SIGNUP_NETWORK = 'shared_signup_network';

    public const REFERRAL_CLUSTER = 'referral_cluster';

    public const STRONG_FLAGS = [
        self::SHARED_DEVICE, self::SHARED_UPI, self::SHARED_PAYMENT_CONTACT, self::SHARED_PAYMENT_EMAIL, self::PAYER_CONTACT_IS_REFERRER_PHONE,
    ];

    private const SHARED_KIND_FLAGS = [
        UserRiskSignal::DEVICE => self::SHARED_DEVICE,
        UserRiskSignal::PAY_VPA => self::SHARED_UPI,
        UserRiskSignal::PAY_CONTACT => self::SHARED_PAYMENT_CONTACT,
        UserRiskSignal::PAY_EMAIL => self::SHARED_PAYMENT_EMAIL,
    ];

    private const CLUSTER_SIZE = 3;

    private const CLUSTER_LOOKBACK = 500;

    private const HASH_CHUNK = 500;

    private const CLUSTER_MAX_HASHES = 1000;

    /** @return array{level: string, flags: list<string>} */
    public function assess(Referral $referral): array
    {
        $friend = $this->signalsOf((int) $referral->referred_user_id);
        $referrer = $this->signalsOf((int) $referral->referrer_user_id);
        $flags = [];

        foreach (self::SHARED_KIND_FLAGS as $kind => $flag) {
            if (array_intersect_key($friend[$kind] ?? [], $referrer[$kind] ?? []) !== []) {
                $flags[] = $flag;
            }
        }
        if (array_intersect_key($friend[UserRiskSignal::SIGNUP_IP] ?? [], $referrer[UserRiskSignal::SIGNUP_IP] ?? []) !== []) {
            $flags[] = self::SHARED_SIGNUP_NETWORK;
        }
        if ($this->payerIsReferrerPhone($referral, $friend)) {
            $flags[] = self::PAYER_CONTACT_IS_REFERRER_PHONE;
        }
        if ($this->isCluster($referral, $friend)) {
            $flags[] = self::REFERRAL_CLUSTER;
        }

        $flags = array_values(array_unique($flags));
        sort($flags);
        $strong = array_intersect($flags, self::STRONG_FLAGS) !== [];

        return [
            'level' => $strong ? Referral::RISK_STRONG : ($flags !== [] ? Referral::RISK_WEAK : Referral::RISK_NONE),
            'flags' => $flags,
        ];
    }

    /** @return array<string, array<string, true>> kind => set of hashes */
    private function signalsOf(int $userId): array
    {
        $signals = [];
        foreach (UserRiskSignal::query()->where('user_id', $userId)->get(['kind', 'value_hmac']) as $row) {
            $signals[$row->kind][$row->value_hmac] = true;
        }

        return $signals;
    }

    /** @param array<string, array<string, true>> $friend */
    private function payerIsReferrerPhone(Referral $referral, array $friend): bool
    {
        $phone = User::query()->whereKey($referral->referrer_user_id)->value('phone_number');
        if (! is_string($phone) || $phone === '' || ($friend[UserRiskSignal::PAY_CONTACT] ?? []) === []) {
            return false;
        }
        $hash = UserRiskSignalRecorder::fingerprint(UserRiskSignal::PAY_CONTACT, $phone);

        return $hash !== null && isset($friend[UserRiskSignal::PAY_CONTACT][$hash]);
    }

    /**
     * Three or more of one referrer's friends share one signal value (a farm of accounts behind one device, network or payer).
     *
     * @param  array<string, array<string, true>>  $friend
     */
    private function isCluster(Referral $referral, array $friend): bool
    {
        $hashes = [];
        foreach ($friend as $set) {
            array_push($hashes, ...array_keys($set));
        }
        if ($hashes === []) {
            return false;
        }

        $friendIds = Referral::query()
            ->where('referrer_user_id', $referral->referrer_user_id)
            ->orderByDesc('id')
            ->limit(self::CLUSTER_LOOKBACK)
            ->pluck('referred_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->push((int) $referral->referred_user_id)
            ->unique()
            ->values();
        if ($friendIds->count() < self::CLUSTER_SIZE) {
            return false;
        }

        $users = [];
        // Bounded: at most CLUSTER_MAX_HASHES hashes, queried in chunks so no IN list grows without limit.
        $hashes = array_slice(array_values(array_unique($hashes)), 0, self::CLUSTER_MAX_HASHES);
        foreach (array_chunk($hashes, self::HASH_CHUNK) as $chunk) {
            $rows = UserRiskSignal::query()
                ->whereIn('user_id', $friendIds)
                ->whereIn('value_hmac', $chunk)
                ->get(['user_id', 'kind', 'value_hmac']);
            foreach ($rows as $row) {
                if (isset($friend[$row->kind][$row->value_hmac])) {
                    $users[$row->kind.'|'.$row->value_hmac][(int) $row->user_id] = true;
                }
            }
        }
        foreach ($users as $set) {
            if (count($set) >= self::CLUSTER_SIZE) {
                return true;
            }
        }

        return false;
    }
}
