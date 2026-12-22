<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Jobs\CollectPaymentRiskSignals;
use App\Jobs\EvaluateReferral;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEvent;
use App\Models\User;
use App\Services\Auth\RegistrationContext;

/**
 * Attributes a new member to the referrer whose code he typed at sign-up. Runs inside the registration transaction.
 * Attribution is written once and never updated: there is no other code path that changes a referral's people.
 */
final class ReferralAttributionService
{
    private const SIGNAL_BACKFILL = 5;

    /** @throws ReferralCodeRejected for every cause, so a client cannot tell whether a code exists. */
    public function attachAtRegistration(User $new, string $accountType, string $raw, RegistrationContext $context, string $source = Referral::SOURCE_APP): Referral
    {
        if ($this->normalizeType($accountType) !== 'boy') {
            throw new ReferralCodeRejected;
        }
        $code = ReferralCodeService::normalize($raw);
        if ($code === null) {
            throw new ReferralCodeRejected;
        }
        $row = ReferralCode::query()->where('code', $code)->where('is_active', true)->first();
        if ($row === null) {
            throw new ReferralCodeRejected;
        }
        $referrer = User::query()->with('profile')->find($row->user_id);
        if ($referrer === null
            || $referrer->getKey() === $new->getKey()
            || $referrer->status !== 'active'
            || $this->normalizeType((string) $referrer->profile?->account_type) !== 'boy') {
            throw new ReferralCodeRejected;
        }

        $referral = new Referral;
        $referral->forceFill([
            'referral_code_id' => $row->getKey(),
            'referrer_user_id' => $referrer->getKey(),
            'referred_user_id' => $new->getKey(),
            'referrer_account_type' => 'boy',
            'referred_account_type' => 'boy',
            'source' => $source === Referral::SOURCE_WEBSITE ? Referral::SOURCE_WEBSITE : Referral::SOURCE_APP,
            'status' => Referral::PENDING,
        ])->save();

        $event = new ReferralEvent(['type' => ReferralEvent::ATTRIBUTED]);
        $event->forceFill(['referral_id' => $referral->getKey()])->save();

        // The referrer's own recent payments feed the shared-payer checks; the friend's evaluation starts at once.
        $purchaseIds = CoinPurchase::query()
            ->where('user_id', $referrer->getKey())
            ->where('provider', 'razorpay')
            ->whereIn('status', [CoinPurchase::PAID, CoinPurchase::PARTIALLY_REFUNDED])
            ->whereNotNull('paid_at')
            ->whereNotNull('provider_payment_id')
            ->orderByDesc('id')
            ->limit(self::SIGNAL_BACKFILL)
            ->pluck('id');
        foreach ($purchaseIds as $purchaseId) {
            CollectPaymentRiskSignals::dispatch((int) $purchaseId)->afterCommit();
        }
        EvaluateReferral::dispatch((int) $referral->getKey(), 'attributed')->afterCommit();

        return $referral;
    }

    private function normalizeType(string $type): string
    {
        return mb_strtolower(trim($type));
    }
}
