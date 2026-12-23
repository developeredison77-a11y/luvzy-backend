<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;

/** The member-facing referral screen payload. Never exposes phone numbers or full surnames. */
final class ReferralSummaryPresenter
{
    private const PER_PAGE = 20;

    private const REWARD_LIMIT = 50;

    public function __construct(
        private readonly ReferralCodeService $codes,
        private readonly ReferralQrMatrix $qr,
    ) {}

    public function forMember(User $boy, int $page = 1): array
    {
        $code = $this->codes->codeFor($boy);
        $shareUrl = $this->codes->shareUrl($code);
        $setting = ReferralSetting::current();
        $threshold = (int) $setting->threshold_minor;
        $referrerId = $boy->getKey();

        $page = max(1, $page);
        $friends = Referral::query()
            ->where('referrer_user_id', $referrerId)
            ->with(['referred:id,name', 'reward:id,referral_id,status'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        $rewards = ReferralReward::query()
            ->where('referrer_user_id', $referrerId)
            ->with('referral.referred:id,name')
            ->orderByDesc('id')
            ->limit(self::REWARD_LIMIT)
            ->get();

        $earned = ReferralReward::query()
            ->where('referrer_user_id', $referrerId)
            ->whereIn('status', [ReferralReward::CREDITED, ReferralReward::REVERSED])
            ->selectRaw('COALESCE(SUM(coins), 0) as credited, COALESCE(SUM(reversed_units), 0) as reversed')
            ->first();

        return [
            'code' => $code->code,
            'share_url' => $shareUrl,
            'qr' => $this->qr->rows($shareUrl),
            'program' => [
                'threshold_minor' => $threshold,
                'reward_coins' => (int) $setting->reward_coins,
                'currency' => 'INR',
            ],
            'totals' => [
                'invited' => Referral::query()->where('referrer_user_id', $referrerId)->count(),
                // "Rewards earned": friends whose reward is credited right now (held, voided and reversed ones do not count).
                'qualified' => ReferralReward::query()->where('referrer_user_id', $referrerId)->where('status', ReferralReward::CREDITED)->count(),
                'coins_earned' => max(0, (int) $earned?->credited - (int) $earned?->reversed),
            ],
            'referrals' => [
                'data' => $friends->getCollection()->map(fn (Referral $referral): array => $this->friend($referral, $threshold))->values()->all(),
                'current_page' => $friends->currentPage(),
                'last_page' => $friends->lastPage(),
                'per_page' => $friends->perPage(),
                'total' => $friends->total(),
            ],
            'rewards' => $rewards->map(fn (ReferralReward $reward): array => [
                'id' => $reward->id,
                'referral_id' => $reward->referral_id,
                'name' => self::displayName($reward->referral?->referred?->name),
                'coins' => (int) $reward->coins,
                'status' => $reward->status,
                'at' => ($reward->credited_at ?? $reward->voided_at ?? $reward->created_at)?->toJSON(),
            ])->values()->all(),
        ];
    }

    private function friend(Referral $referral, int $threshold): array
    {
        $spent = min((int) $referral->qualifying_minor, $threshold);

        return [
            'id' => $referral->id,
            'name' => self::displayName($referral->referred?->name),
            'joined_at' => $referral->created_at?->toJSON(),
            'spent_minor' => $spent,
            'progress_percent' => $threshold > 0 ? (int) min(100, intdiv($spent * 100, $threshold)) : 0,
            'status' => $this->status($referral->reward?->status),
        ];
    }

    private function status(?string $rewardStatus): string
    {
        return match ($rewardStatus) {
            ReferralReward::CREDITED => 'reward_earned',
            ReferralReward::PENDING_REVIEW => 'under_review',
            ReferralReward::VOIDED => 'not_eligible',
            ReferralReward::REVERSED => 'reversed',
            default => 'in_progress',
        };
    }

    /** First name plus the initial of the last name: "Arjun Kumar" becomes "Arjun K.". */
    public static function displayName(?string $name): string
    {
        $parts = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return 'Member';
        }
        if (count($parts) === 1) {
            return $parts[0];
        }

        return $parts[0].' '.mb_strtoupper(mb_substr($parts[array_key_last($parts)], 0, 1)).'.';
    }
}
