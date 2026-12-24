<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\CallRating;
use App\Models\CallSession;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Read model for the admin Calls pages. Phone numbers are masked; no call media or tokens are stored or shown. */
final class CallSessionReportService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<CallSession>
     */
    public function query(AdminUser $admin, array $filters): Builder
    {
        $canSearchPhone = $admin->hasPermission('users.contact.view');

        return CallSession::query()
            ->with(['caller:id,name,phone_number', 'callee:id,name,phone_number', 'rating.rater:id,name', 'rating.rated:id,name'])
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->when($filters['type'] ?? null, fn (Builder $builder, string $type) => $builder->where('type', $type))
            ->when($filters['mode'] ?? null, fn (Builder $builder, string $mode) => $builder->where('mode', $mode))
            ->when($filters['rating'] ?? null, fn (Builder $builder, string $rating) => match ($rating) {
                'rated' => $builder->whereHas('rating', fn (Builder $query) => $query->where('skipped', false)->whereNotNull('stars')),
                'skipped' => $builder->whereHas('rating', fn (Builder $query) => $query->where('skipped', true)),
                'unrated' => $builder->whereDoesntHave('rating'),
                default => $builder->whereHas('rating', fn (Builder $query) => $query->where('skipped', false)->where('stars', (int) $rating)),
            })
            ->when($filters['search'] ?? null, function (Builder $builder, string $search) use ($canSearchPhone): void {
                $matchesUser = function (Builder $user) use ($search, $canSearchPhone): void {
                    LikeSearch::where($user, 'name', $search);
                    if ($canSearchPhone) {
                        LikeSearch::where($user, 'phone_number', $search, or: true);
                    }
                };
                $builder->where(function (Builder $nested) use ($search, $matchesUser): void {
                    $nested->whereHas('caller', $matchesUser)->orWhereHas('callee', $matchesUser);
                    if (ctype_digit($search)) {
                        $nested->orWhere('id', (int) $search)->orWhere('caller_id', (int) $search)->orWhere('callee_id', (int) $search);
                    }
                });
            })
            ->when($filters['from'] ?? null, fn (Builder $builder, string $from) => $builder->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $builder, string $to) => $builder->where('created_at', '<=', Carbon::parse($to)->endOfDay()));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $base = CallSession::query()
            ->when($filters['from'] ?? null, fn (Builder $builder, string $from) => $builder->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $builder, string $to) => $builder->where('created_at', '<=', Carbon::parse($to)->endOfDay()));

        $totals = (clone $base)->selectRaw('COALESCE(SUM(billed_minutes), 0) as minutes, COALESCE(SUM(coins_charged), 0) as coins, COALESCE(SUM(host_earnings_paise), 0) as earnings, COALESCE(SUM(gift_coins), 0) as gift_coins, COALESCE(SUM(gift_host_earnings_paise), 0) as gift_earnings')->first();

        return [
            'statuses' => (clone $base)->selectRaw('status, COUNT(*) as calls')->groupBy('status')->pluck('calls', 'status')
                ->map(static fn ($count): int => (int) $count)->all(),
            'billedMinutes' => (int) ($totals->minutes ?? 0),
            'coinsCharged' => (int) ($totals->coins ?? 0),
            'hostEarningsPaise' => (int) ($totals->earnings ?? 0),
            'giftCoins' => (int) ($totals->gift_coins ?? 0),
            'giftHostEarningsPaise' => (int) ($totals->gift_earnings ?? 0),
            'ratings' => $this->ratingSummary($base),
        ];
    }

    /**
     * Star ratings of the calls in the date range: skipped rows are counted apart and never averaged.
     *
     * @param  Builder<CallSession>  $base
     * @return array{count: int, average: float|null, skipped: int}
     */
    private function ratingSummary(Builder $base): array
    {
        $ids = (clone $base)->select('call_sessions.id');
        $rated = fn () => CallRating::query()->whereIn('call_session_id', $ids)->where('skipped', false)->whereNotNull('stars');
        $count = $rated()->count();

        return [
            'count' => $count,
            'average' => $count > 0 ? round((float) $rated()->avg('stars'), 2) : null,
            'skipped' => CallRating::query()->whereIn('call_session_id', $ids)->where('skipped', true)->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function row(CallSession $call): array
    {
        return [
            'id' => $call->id,
            'type' => $call->type,
            'mode' => $call->mode,
            'status' => $call->status,
            'callerId' => $call->caller_id,
            'callerName' => $this->name($call->caller),
            'calleeId' => $call->callee_id,
            'calleeName' => $this->name($call->callee),
            'isBillable' => $call->is_billable,
            'rateCoinsPerMinute' => $call->rate_coins_per_minute,
            'billedMinutes' => $call->billed_minutes,
            'coinsCharged' => $call->coins_charged,
            'hostEarningsPaise' => $call->host_earnings_paise,
            'giftCoins' => (int) $call->gift_coins,
            'giftHostEarningsPaise' => (int) $call->gift_host_earnings_paise,
            'durationSeconds' => $this->duration($call),
            'endReason' => $call->end_reason,
            'createdAt' => $call->created_at?->toISOString(),
            'rating' => $this->rating($call),
        ];
    }

    /** The caller's rating of the host, or null when the call was never rated or skipped. @return array<string, mixed>|null */
    private function rating(CallSession $call): ?array
    {
        $rating = $call->rating;

        return $rating === null ? null : [
            'stars' => $rating->skipped ? null : $rating->stars,
            'comment' => $rating->skipped ? null : $rating->comment,
            'skipped' => (bool) $rating->skipped,
            'raterId' => $rating->rater_user_id,
            'raterName' => $this->name($rating->rater),
            'ratedId' => $rating->rated_user_id,
            'ratedName' => $this->name($rating->rated),
            'createdAt' => $rating->created_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(CallSession $call, AdminUser $admin): array
    {
        $call->loadMissing(['caller:id,name,phone_number,status', 'callee:id,name,phone_number,status', 'rating.rater:id,name', 'rating.rated:id,name']);
        $canViewLedger = $admin->hasPermission('wallets.view');

        return [
            'call' => $this->row($call) + [
                'channel' => $call->channel_name,
                'commissionPercentage' => $call->commission_percentage,
                'coinValueInr' => $call->coin_value_micro_inr === null ? null : $this->microInr($call->coin_value_micro_inr),
                'hostPlan' => $call->host_call_plan_id ? HostCallPlan::query()->whereKey($call->host_call_plan_id)->value('name') : null,
                'endedBy' => $this->endedBy($call),
                'ringExpiresAt' => $call->ring_expires_at?->toISOString(),
                'answeredAt' => $call->answered_at?->toISOString(),
                'endedAt' => $call->ended_at?->toISOString(),
                'fundedUntil' => $call->funded_until?->toISOString(),
            ],
            'participants' => [
                'caller' => $this->participant($call->caller),
                'callee' => $this->participant($call->callee),
            ],
            'timeline' => $this->timeline($call),
            'ledger' => $canViewLedger
                ? WalletLedgerEntry::query()->whereIn('reference_type', ['call_minute', 'call_gift', 'call_gift_earning', 'call_minute_earning', 'call_minute_reversal', 'call_grace_refund', 'call_earning_recovery', 'call_grace_earning_recovery', 'call_earning_receivable_recovery'])
                    ->where('reference_id', (string) $call->getKey())->orderBy('id')->get()
                    ->map(static fn (WalletLedgerEntry $entry): array => [
                        'id' => $entry->id,
                        'direction' => $entry->direction,
                        'units' => $entry->units,
                        'referenceType' => $entry->reference_type,
                        'reason' => $entry->reason,
                        'createdAt' => $entry->created_at?->toISOString(),
                    ])->values()
                : null,
            'can' => ['viewUser' => $admin->hasPermission('users.view'), 'endCall' => $admin->hasPermission('calls.end')],
        ];
    }

    private function name(?User $user): ?string
    {
        return $user ? ($user->name ?: 'Unnamed user') : null;
    }

    /** @return array<string, mixed>|null */
    private function participant(?User $user): ?array
    {
        return $user ? [
            'id' => $user->id,
            'name' => $this->name($user),
            'phone' => PhoneMask::mask($user->phone_number),
            'status' => $user->status,
        ] : null;
    }

    private function duration(CallSession $call): ?int
    {
        if ($call->answered_at === null || $call->ended_at === null) {
            return null;
        }

        return max(0, (int) $call->answered_at->diffInSeconds($call->ended_at));
    }

    private function endedBy(CallSession $call): ?string
    {
        return match (true) {
            $call->ended_by_user_id === null => null,
            (int) $call->ended_by_user_id === (int) $call->caller_id => 'Caller',
            (int) $call->ended_by_user_id === (int) $call->callee_id => 'Callee',
            default => 'Participant removed',
        };
    }

    private function microInr(int $micro): string
    {
        return intdiv($micro, 1_000_000).'.'.str_pad((string) ($micro % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** @return list<array{at: string|null, label: string, detail: string|null, tone: string}> */
    private function timeline(CallSession $call): array
    {
        $items = [[
            'at' => $call->created_at?->toISOString(),
            'label' => 'Call requested',
            'detail' => ucfirst($call->type).' · '.$call->mode.($call->is_billable ? ' · '.$call->rate_coins_per_minute.' coins/min' : ' · free call'),
            'tone' => 'neutral',
        ]];
        if ($call->answered_at !== null) {
            $items[] = ['at' => $call->answered_at->toISOString(), 'label' => 'Answered', 'detail' => $call->billed_minutes > 0 ? 'Minute 1 charged on accept' : null, 'tone' => 'success'];
        }
        if ($call->funded_until !== null && $call->billed_minutes > 0) {
            $items[] = ['at' => $call->funded_until->toISOString(), 'label' => 'Funded until', 'detail' => $call->billed_minutes.' prepaid minute(s) · '.$call->coins_charged.' coins', 'tone' => 'neutral'];
        }
        if ($call->ended_at !== null || ! $call->isActive()) {
            $items[] = [
                'at' => ($call->ended_at ?? $call->updated_at)?->toISOString(),
                'label' => 'Ended · '.$call->status,
                'detail' => trim(($call->end_reason ? 'Reason: '.str_replace('_', ' ', $call->end_reason) : '').($this->endedBy($call) ? ' · by '.$this->endedBy($call) : ''), ' ·'),
                'tone' => in_array($call->status, [CallSession::STATUS_FAILED], true) || $call->end_reason === 'insufficient_balance' ? 'danger' : 'neutral',
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']));

        return $items;
    }
}
