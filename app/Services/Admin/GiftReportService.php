<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\CallGift;
use App\Services\HostEarningsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the admin Gifts page. Gross is computed per gift from the call's coin value snapshot, rounded
 * half-up to the paisa exactly as RevenueShareCalculator::split does; platform = gross - host.
 */
final class GiftReportService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<CallGift>
     */
    public function query(array $filters): Builder
    {
        return CallGift::query()
            ->join('call_sessions', 'call_sessions.id', '=', 'call_gifts.call_session_id')
            ->select('call_gifts.*')
            ->selectRaw($this->grossExpression().' as gross_paise')
            ->with(['sender:id,name', 'recipient:id,name'])
            ->when($filters['from'] ?? null, fn (Builder $builder, string $from) => $builder->where('call_gifts.created_at', '>=', $this->istDay($from)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $builder, string $to) => $builder->where('call_gifts.created_at', '<=', $this->istDay($to)->endOfDay()->utc()))
            ->when($filters['sender'] ?? null, fn (Builder $builder, string $term) => $this->matchUser($builder, 'sender_user_id', $term))
            ->when($filters['recipient'] ?? null, fn (Builder $builder, string $term) => $this->matchUser($builder, 'recipient_user_id', $term))
            ->when(isset($filters['min_coins']), fn (Builder $builder) => $builder->where('call_gifts.coins', '>=', (int) $filters['min_coins']))
            ->when($filters['source'] ?? null, fn (Builder $builder, string $source) => $source === 'request'
                ? $builder->whereNotNull('call_gifts.call_gift_request_id')
                : $builder->whereNull('call_gifts.call_gift_request_id'));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count:int,coins:int,hostPaise:int,grossPaise:int,platformPaise:int}
     */
    public function summary(array $filters): array
    {
        $totals = $this->query($filters)->toBase()
            ->cloneWithout(['columns'])->cloneWithoutBindings(['select'])
            ->selectRaw('COUNT(*) as gift_count, COALESCE(SUM(call_gifts.coins), 0) as coins, COALESCE(SUM(call_gifts.host_paise), 0) as host_paise, COALESCE(SUM('.$this->grossExpression().'), 0) as gross_paise')
            ->first();

        $host = (int) ($totals->host_paise ?? 0);
        $gross = (int) ($totals->gross_paise ?? 0);

        return [
            'count' => (int) ($totals->gift_count ?? 0),
            'coins' => (int) ($totals->coins ?? 0),
            'hostPaise' => $host,
            'grossPaise' => $gross,
            'platformPaise' => $gross - $host,
        ];
    }

    /** @return array<string, mixed> */
    public function row(CallGift $gift): array
    {
        $gross = (int) $gift->getAttribute('gross_paise');

        return [
            'id' => $gift->id,
            'createdAt' => $gift->created_at?->toISOString(),
            'sender' => ['id' => $gift->sender_user_id, 'name' => $gift->sender?->name],
            'recipient' => ['id' => $gift->recipient_user_id, 'name' => $gift->recipient?->name],
            'callId' => $gift->call_session_id,
            'gift' => ['id' => $gift->gift_id, 'name' => $gift->displayName(), 'imageUrl' => $gift->imageUrl()],
            'coins' => $gift->coins,
            'hostPaise' => $gift->host_paise,
            'grossPaise' => $gross,
            'platformPaise' => $gross - $gift->host_paise,
            'fromRequest' => $gift->call_gift_request_id !== null,
            'requestId' => $gift->call_gift_request_id,
        ];
    }

    /** coins x micro-INR per coin / 10,000 = paise, rounded half-up (integer maths on both drivers). */
    private function grossExpression(): string
    {
        $numerator = '(call_gifts.coins * call_sessions.coin_value_micro_inr + 5000)';

        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? "FLOOR({$numerator} / 10000)"
            : "({$numerator} / 10000)";
    }

    private function istDay(string $date): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $date, HostEarningsService::REPORTING_TIMEZONE);
    }

    /**
     * @param  Builder<CallGift>  $builder
     * @return Builder<CallGift>
     */
    private function matchUser(Builder $builder, string $column, string $term): Builder
    {
        return $builder->where(function (Builder $nested) use ($column, $term): void {
            $nested->whereHas($column === 'sender_user_id' ? 'sender' : 'recipient', fn (Builder $user) => LikeSearch::where($user, 'name', $term));
            if (ctype_digit($term)) {
                $nested->orWhere('call_gifts.'.$column, (int) $term);
            }
        });
    }
}
