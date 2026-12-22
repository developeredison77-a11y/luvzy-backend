<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\ReferralEarningHold;
use Illuminate\Support\Collection;

/** Shapes referral earning holds for the admin pages: fixed query count, ids and amounts only, no phones or signals. */
final class ReferralHoldPresenter
{
    /**
     * @param  Collection<int, ReferralEarningHold>  $holds
     * @return list<array<string, mixed>>
     */
    public function rows(Collection $holds, bool $canViewReferrals): array
    {
        $holds->loadMissing(['reward:id,referral_id,referrer_user_id,case_status,case_reason', 'debitEntry:id,units,idempotency_key,reference_type,reference_id,created_at', 'earningEntry:id,units']);

        return $holds->map(function (ReferralEarningHold $hold) use ($canViewReferrals): array {
            $debit = $hold->debitEntry;

            return [
                'id' => $hold->id,
                'status' => $hold->status,
                'basis' => $hold->basis,
                'hostUserId' => (int) $hold->host_user_id,
                'rewardId' => (int) $hold->referral_reward_id,
                // The case link needs referrals.view: without it only the plain case number is shown.
                'referralId' => $canViewReferrals ? (int) $hold->reward?->referral_id : null,
                'caseNumber' => (int) $hold->reward?->referral_id,
                'caseStatus' => $hold->reward?->case_status,
                'caseReason' => $hold->reward?->case_reason,
                'referrerUserId' => (int) $hold->reward?->referrer_user_id,
                'source' => $this->source($debit?->reference_type, $debit?->reference_id, $debit?->idempotency_key),
                'spentAt' => $debit?->created_at?->toIso8601String(),
                'coinsSpent' => (int) $debit?->units,
                'rewardCoins' => (int) $hold->attributed_coins,
                'earningPaise' => (int) $hold->earningEntry?->units,
                'heldPaise' => (int) $hold->held_paise,
                'releasedAt' => $hold->released_at?->toIso8601String(),
                'releaseReason' => $hold->release_reason,
            ];
        })->values()->all();
    }

    private function source(?string $type, ?string $reference, ?string $key): string
    {
        return match ($type) {
            'call_minute' => 'Call #'.$reference.' minute '.(preg_match('/:minute:(\d+)$/', (string) $key, $match) === 1 ? $match[1] : '?'),
            'call_gift' => 'Gift on call #'.$reference,
            'chat_message_allowance' => 'Chat pack #'.$reference,
            default => 'Spend',
        };
    }
}
