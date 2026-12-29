<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\HostEarningsQueryRequest;
use App\Http\Requests\Api\StoreHostPayoutAccountRequest;
use App\Http\Requests\Api\StoreHostWithdrawalRequest;
use App\Models\CallSession;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Services\Calls\CallPayloadBuilder;
use App\Services\Fraud\PayoutAccountFingerprintService;
use App\Services\HostEarningsService;
use App\Services\HostWithdrawalService;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\EarningsMaturationService;
use App\Support\GiftImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class HostEarningsController extends Controller
{
    public function overview(HostEarningsQueryRequest $request, HostEarningsService $earnings, HostWithdrawalService $withdrawals): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $reserved = (int) WithdrawalRequest::query()->where('user_id', $host->getKey())
            ->whereIn('status', HostWithdrawalService::RESERVED_STATUSES)->sum('amount_minor');
        $completed = (int) WithdrawalRequest::query()->where('user_id', $host->getKey())->where('status', 'completed')->sum('amount_minor');
        // What was transferred to her: the net after any service fee (older rows have no fee recorded).
        $paidOut = (int) WithdrawalRequest::query()->where('user_id', $host->getKey())->where('status', 'completed')->sum(DB::raw('COALESCE(net_payable_minor, amount_minor)'));

        $eligibility = $withdrawals->eligibility($host);

        return $this->privateJson([
            'currency' => 'INR',
            'withdrawable_balance' => $eligibility['withdrawable_balance'],
            'available_balance' => $eligibility['withdrawable_balance'],
            // Legacy keys: earnings are withdrawable immediately, so pending is always 0.00 and the day count is informational.
            'pending_earnings' => $eligibility['pending_balance'] ?? '0.00',
            'pending_next_release_at' => $eligibility['pending_next_release_at'],
            'earnings_hold_days' => $eligibility['earnings_hold_days'],
            'payout_target_days' => $eligibility['payout_target_days'],
            'reserved_withdrawals' => $earnings->balanceRupees($reserved),
            'lifetime_earnings' => $earnings->balanceRupees($earnings->interactionPaise($host)),
            'total_withdrawn' => $earnings->balanceRupees($completed),
            'total_paid_out' => $earnings->balanceRupees($paidOut),
            'earnings_data_available' => true,
            'coin_display' => null,
            'withdrawal' => [
                'minimum_amount' => $eligibility['minimum_withdrawal'],
                'currency' => 'INR',
                'is_eligible' => $eligibility['is_eligible'],
            ],
        ]);
    }

    public function statistics(HostEarningsQueryRequest $request, HostEarningsService $earnings): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $now = Carbon::now(HostEarningsService::REPORTING_TIMEZONE);
        $periods = [
            'today' => [$now->copy()->startOfDay(), $now->copy()->startOfDay()->addDay(), $now->copy()->startOfDay()->subDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->startOfWeek()->addWeek(), $now->copy()->startOfWeek()->subWeek()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->startOfMonth()->addMonth(), $now->copy()->startOfMonth()->subMonth()],
        ];

        $metrics = [];
        foreach ($periods as $name => [$start, $end, $previousStart]) {
            $current = $earnings->interactionPaise($host, $start->copy()->utc(), $end->copy()->utc());
            // Like-for-like: the previous period up to the same point (today
            // 00:00-05:40 against yesterday 00:00-05:40), so a period that has
            // only just started does not read as a -100% drop.
            $previousEnd = $previousStart->copy()->addSeconds((int) $start->diffInSeconds($now));
            if ($previousEnd->greaterThan($start)) {
                $previousEnd = $start->copy();
            }
            $previous = $earnings->interactionPaise($host, $previousStart->copy()->utc(), $previousEnd->utc());
            $metrics[$name] = [
                'amount' => $earnings->balanceRupees($current),
                'previous_period_amount' => $earnings->balanceRupees($previous),
                'growth_percentage' => $earnings->growthPercentage($current, $previous),
                'status' => 'available',
            ];
        }

        return $this->privateJson([
            'currency' => 'INR',
            'basis' => 'finalized host interaction earnings',
            'earnings_data_available' => true,
        ] + $metrics);
    }

    public function chart(HostEarningsQueryRequest $request, HostEarningsService $earnings): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $period = $request->validated('period', '7d');
        $today = Carbon::now(HostEarningsService::REPORTING_TIMEZONE)->startOfDay();
        $from = match ($period) {
            '30d' => $today->copy()->subDays(29),
            'month' => $today->copy()->startOfMonth(),
            default => $today->copy()->subDays(6),
        };
        $daily = $earnings->dailyInteractionPaise($host, $from, $today);
        $points = [];
        $total = 0;
        for ($day = $from->copy(); $day->lte($today); $day->addDay()) {
            $paise = $daily[$day->toDateString()] ?? 0;
            $total += $paise;
            $points[] = ['date' => $day->toDateString(), 'label' => $day->format('j M'), 'earnings_amount' => $earnings->balanceRupees($paise)];
        }

        return $this->privateJson([
            'period' => $period,
            'currency' => 'INR',
            'granularity' => 'day',
            'earnings_data_available' => true,
            'total_earnings' => $earnings->balanceRupees($total),
            'points' => $points,
        ]);
    }

    public function transactions(HostEarningsQueryRequest $request, HostEarningsService $earnings, CallEarningsReceivableService $receivables): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $wallet = $earnings->earningsWallet($host);
        $filters = $request->validated();
        $type = $filters['type'] ?? 'all';
        $referenceTypes = match ($type) {
            'call', 'audio', 'video' => [HostEarningsService::CALL_EARNING, 'call_earning_recovery', 'call_grace_earning_recovery', 'call_earning_receivable_recovery'],
            'chat' => [HostEarningsService::CHAT_EARNING],
            'gift' => [HostEarningsService::GIFT_EARNING],
            'adjustment' => [HostEarningsService::ADJUSTMENT],
            default => [HostEarningsService::CALL_EARNING, 'call_earning_recovery', 'call_grace_earning_recovery', 'call_earning_receivable_recovery', HostEarningsService::CHAT_EARNING, HostEarningsService::GIFT_EARNING, HostEarningsService::ADJUSTMENT],
        };

        $query = WalletLedgerEntry::query()->whereRaw('1 = 0');
        // Every row here is a finalized ledger posting; any other status filter matches nothing.
        if ($wallet && (! isset($filters['status']) || $filters['status'] === 'finalized')) {
            $query = WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())->whereIn('reference_type', $referenceTypes);
            if (in_array($type, ['audio', 'video'], true)) {
                $query->whereExists(static fn ($call) => $call->selectRaw('1')->from('call_sessions')
                    ->whereColumn('call_sessions.id', 'wallet_ledger_entries.reference_id')
                    ->where('call_sessions.callee_id', $host->getKey())
                    ->where('call_sessions.type', $type));
            }
            if (($filters['date_from'] ?? null) || ($filters['date_to'] ?? null)) {
                $from = $filters['date_from'] ?? '1970-01-01';
                $to = $filters['date_to'] ?? Carbon::now(HostEarningsService::REPORTING_TIMEZONE)->toDateString();
                [$start, $end] = $earnings->utcBounds($from, $to);
                $query->whereBetween('created_at', [$start, $end]);
            }
        }

        if (($filters['group'] ?? null) === 'call') {
            $history = $this->groupedCallTransactions($query, $host, (int) ($filters['per_page'] ?? 20));
            $history['outstanding_receivable_paise'] = $receivables->outstanding((int) $host->getKey());

            return $this->privateJson($history);
        }

        $rows = $query->latest('created_at')->latest('id')->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();

        $entries = $rows->getCollection();
        $calls = CallSession::query()->where('callee_id', $host->getKey())
            ->whereIn('id', $entries->whereIn('reference_type', [HostEarningsService::CALL_EARNING, HostEarningsService::GIFT_EARNING, 'call_earning_recovery', 'call_grace_earning_recovery', 'call_earning_receivable_recovery'])->pluck('reference_id')->filter(static fn ($id): bool => ctype_digit((string) $id))->map(static fn ($id): int => (int) $id)->all())
            ->get()->keyBy('id');
        $grants = DB::table('chat_message_allowance_grants')->where('host_user_id', $host->getKey())
            ->whereIn('id', $entries->where('reference_type', HostEarningsService::CHAT_EARNING)->pluck('reference_id')->filter(static fn ($id): bool => ctype_digit((string) $id))->map(static fn ($id): int => (int) $id)->all())
            ->get(['id', 'coins_charged', 'plan_snapshot'])->keyBy('id');

        $giftIds = $entries->where('reference_type', HostEarningsService::GIFT_EARNING)
            ->map(static fn (WalletLedgerEntry $entry): ?int => preg_match('/:gift:(\d+):earning\z/', (string) $entry->idempotency_key, $matches) === 1 ? (int) $matches[1] : null)
            ->filter()->unique()->values()->all();
        $gifts = DB::table('call_gifts')->where('recipient_user_id', $host->getKey())->whereIn('id', $giftIds)->get(['id', 'coins', 'gift_name', 'gift_image_path'])->keyBy('id');

        $rows->getCollection()->transform(fn (WalletLedgerEntry $entry): array => $this->transactionResource($entry, $calls, $grants, $gifts));

        $history = $rows->toArray();
        $history['outstanding_receivable_paise'] = $receivables->outstanding((int) $host->getKey());

        return $this->privateJson($history);
    }

    public function eligibility(HostEarningsQueryRequest $request, HostEarningsService $earnings, HostWithdrawalService $withdrawals): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());

        return $this->privateJson($withdrawals->eligibility($host));
    }

    public function createWithdrawal(StoreHostWithdrawalRequest $request, HostEarningsService $earnings, HostWithdrawalService $service): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $withdrawal = $service->create(
            $host,
            $request->validated('amount'),
            (int) $request->validated('payout_account_id'),
            $request->validated('idempotency_key'),
            $request->validated('expected_service_fee_basis_points') === null ? null : (int) $request->validated('expected_service_fee_basis_points'),
            $request->validated('expected_handling_charge'),
        );

        return $this->privateJson($this->withdrawalResource($withdrawal), 201);
    }

    public function cancelWithdrawal(Request $request, HostEarningsService $earnings, HostWithdrawalService $service, int $withdrawal): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());

        return $this->privateJson($this->withdrawalResource($service->cancel($host, $withdrawal)));
    }

    public function withdrawals(HostEarningsQueryRequest $request, HostEarningsService $earnings): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $filters = $request->validated();
        $query = WithdrawalRequest::query()->where('user_id', $host->getKey())
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->when($filters['date_from'] ?? null, fn (Builder $builder, string $date) => $builder->where('requested_at', '>=', Carbon::parse($date, HostEarningsService::REPORTING_TIMEZONE)->startOfDay()->utc()))
            ->when($filters['date_to'] ?? null, fn (Builder $builder, string $date) => $builder->where('requested_at', '<=', Carbon::parse($date, HostEarningsService::REPORTING_TIMEZONE)->endOfDay()->utc()));
        $page = $query->with('payoutDetails')->latest('requested_at')->latest('id')->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
        $page->getCollection()->transform(fn (WithdrawalRequest $withdrawal): array => $this->withdrawalResource($withdrawal));

        return $this->privateJson($page);
    }

    public function payoutAccount(HostEarningsQueryRequest $request, HostEarningsService $earnings): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $account = HostPayoutAccount::query()->where('user_id', $host->getKey())->first();

        return $this->privateJson(['payout_account' => $account ? $this->payoutResource($account) : null]);
    }

    public function savePayoutAccount(StoreHostPayoutAccountRequest $request, HostEarningsService $earnings): JsonResponse
    {
        $host = $earnings->eligibleHost($request->user());
        $values = $request->validated();
        $account = DB::transaction(function () use ($host, $values): HostPayoutAccount {
            User::query()->lockForUpdate()->findOrFail($host->getKey());
            $account = HostPayoutAccount::query()->where('user_id', $host->getKey())->lockForUpdate()->first();
            $isNew = ! $account;
            if (! $account) {
                $account = new HostPayoutAccount(['user_id' => $host->getKey()]);
            }
            $changed = array_values(array_filter(array_keys($values), static fn (string $key): bool => $isNew || ! hash_equals((string) $account->getAttribute($key), (string) $values[$key])
            ));
            $attributes = array_intersect_key($values, array_flip($isNew ? array_keys($values) : $changed));
            if ($isNew || in_array('account_number', $changed, true)) {
                $attributes['account_number_last4'] = substr($values['account_number'], -4);
            }
            $account->fill($attributes);
            // Keyed hash of number + IFSC so a bank account shared by several hosts can be found (review signal only).
            $account->forceFill(['account_fingerprint' => PayoutAccountFingerprintService::forAccount($account)]);
            if (Schema::hasColumn('host_payout_accounts', 'bank_fingerprint')) {
                $account->forceFill(['bank_fingerprint' => PayoutAccountFingerprintService::bankForAccount($account)]);
            }
            // New or changed bank details always need verifying again (set explicitly: these are not mass-assignable).
            if ($isNew || $changed !== []) {
                $account->forceFill(['verification_status' => 'pending', 'verified_at' => null]);
            }
            $account->save();
            DB::table('host_payout_account_audits')->insert([
                'host_payout_account_id' => $account->getKey(),
                'user_id' => $host->getKey(),
                'action' => $isNew ? 'created' : ($changed === [] ? 'unchanged_resubmitted' : 'updated'),
                'changed_fields' => json_encode($changed, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $account;
        });

        return $this->privateJson(['payout_account' => $this->payoutResource($account)], 201);
    }

    /**
     * One row per call (minute earnings plus short-call reductions folded in); every other ledger entry stays its own row.
     * The already filtered entry query is grouped in SQL with portable CASE expressions, so paging counts grouped rows.
     *
     * @param  Builder<WalletLedgerEntry>  $query
     * @return array<string, mixed>
     */
    private function groupedCallTransactions(Builder $query, User $host, int $perPage): array
    {
        $earning = HostEarningsService::CALL_EARNING;
        $recoveries = ['call_earning_recovery', 'call_grace_earning_recovery', 'call_earning_receivable_recovery'];
        $family = "'".implode("','", [$earning, ...$recoveries])."'";
        $recoveryList = "'".implode("','", $recoveries)."'";

        $grouped = $query->toBase()->selectRaw(
            "CASE WHEN reference_type IN ({$family}) THEN 0 ELSE id END AS row_id, "
            ."CASE WHEN reference_type IN ({$family}) THEN reference_id ELSE NULL END AS call_ref, "
            .'MIN(created_at) AS first_at, MAX(created_at) AS last_at, MIN(id) AS min_id, '
            ."SUM(CASE WHEN reference_type = '{$earning}' AND direction = 'credit' THEN units ELSE 0 END) AS earned_paise, "
            ."SUM(CASE WHEN reference_type = '{$earning}' AND direction = 'credit' THEN 1 ELSE 0 END) AS minutes, "
            ."SUM(CASE WHEN reference_type IN ({$recoveryList}) AND direction = 'debit' THEN units ELSE 0 END) AS reduced_paise"
        )->groupByRaw("CASE WHEN reference_type IN ({$family}) THEN 0 ELSE id END, CASE WHEN reference_type IN ({$family}) THEN reference_id ELSE NULL END");

        $rows = DB::query()->fromSub($grouped, 'grouped_entries')
            ->orderByDesc('first_at')->orderByDesc('min_id')
            ->paginate($perPage)->withQueryString();

        $items = $rows->getCollection();
        $entries = WalletLedgerEntry::query()->whereIn('id', $items->where('row_id', '>', 0)->pluck('row_id')->map(static fn ($id): int => (int) $id)->all())->get()->keyBy('id');
        $callIds = $items->whereNotNull('call_ref')->pluck('call_ref')
            ->merge($entries->where('reference_type', HostEarningsService::GIFT_EARNING)->pluck('reference_id'))
            ->filter(static fn ($id): bool => ctype_digit((string) $id))->map(static fn ($id): int => (int) $id)->unique()->all();
        $calls = CallSession::query()->where('callee_id', $host->getKey())->whereIn('id', $callIds)->get()->keyBy('id');
        $grants = DB::table('chat_message_allowance_grants')->where('host_user_id', $host->getKey())
            ->whereIn('id', $entries->where('reference_type', HostEarningsService::CHAT_EARNING)->pluck('reference_id')->filter(static fn ($id): bool => ctype_digit((string) $id))->map(static fn ($id): int => (int) $id)->all())
            ->get(['id', 'coins_charged', 'plan_snapshot'])->keyBy('id');
        $giftIds = $entries->where('reference_type', HostEarningsService::GIFT_EARNING)
            ->map(static fn (WalletLedgerEntry $entry): ?int => preg_match('/:gift:(\d+):earning\z/', (string) $entry->idempotency_key, $matches) === 1 ? (int) $matches[1] : null)
            ->filter()->unique()->values()->all();
        $gifts = DB::table('call_gifts')->where('recipient_user_id', $host->getKey())->whereIn('id', $giftIds)->get(['id', 'coins', 'gift_name', 'gift_image_path'])->keyBy('id');

        $rows->getCollection()->transform(function (object $row) use ($entries, $calls, $grants, $gifts): array {
            if ((int) $row->row_id > 0) {
                return $this->transactionResource($entries->get((int) $row->row_id), $calls, $grants, $gifts);
            }

            return $this->callGroupResource($row, $calls->get((int) $row->call_ref));
        });

        return $rows->toArray();
    }

    private function callGroupResource(object $row, ?CallSession $call): array
    {
        $earned = (int) $row->earned_paise;
        $reduced = (int) $row->reduced_paise;
        $net = $earned - $reduced;
        $ref = 'call:'.$row->call_ref;
        // Same rule as the call history (whole seconds, capped at the funded time), so both screens agree.
        $duration = $call?->answered_at && $call->ended_at ? app(CallPayloadBuilder::class)->durationSeconds($call, Carbon::now()) : null;

        return [
            'transaction_id' => $ref,
            'type' => $call?->type ?? 'call',
            'interaction_reference' => $ref,
            'date' => Carbon::parse($row->first_at, config('app.timezone'))->toIso8601String(),
            'last_activity_at' => Carbon::parse($row->last_at, config('app.timezone'))->toIso8601String(),
            'minutes' => (int) $row->minutes,
            'earned_paise' => $earned,
            'reduced_paise' => $reduced,
            'duration_seconds' => $duration,
            'coins_consumed' => $call ? (int) $call->rate_coins_per_minute : null,
            'gross_eligible_revenue' => null,
            'direct_expense_attribution' => null,
            'commission_percentage' => $call?->commission_percentage,
            'host_earnings' => $net,
            'refund_or_reversal_adjustment' => $reduced > 0 ? -$reduced : null,
            'finalized_amount' => $net,
            'unit_code' => 'INR_PAISE',
            'currency' => 'INR_PAISE',
            'status' => 'finalized',
        ];
    }

    /**
     * @param  Collection<int, CallSession>  $calls
     * @param  Collection<int, object>  $grants
     * @param  Collection<int, object>  $gifts
     */
    private function transactionResource(WalletLedgerEntry $entry, $calls, $grants, $gifts): array
    {
        $signed = $entry->direction === 'credit' ? (int) $entry->units : -(int) $entry->units;
        $resource = [
            'transaction_id' => (string) $entry->getKey(),
            'type' => 'adjustment',
            'interaction_reference' => null,
            'date' => $entry->created_at?->toIso8601String(),
            'coins_consumed' => null,
            'gross_eligible_revenue' => null,
            'direct_expense_attribution' => null,
            'commission_percentage' => null,
            'host_earnings' => null,
            'refund_or_reversal_adjustment' => null,
            'finalized_amount' => $signed,
            'unit_code' => 'INR_PAISE',
            'currency' => 'INR_PAISE',
            'status' => 'finalized_adjustment',
        ];

        if ($entry->reference_type === HostEarningsService::CALL_EARNING) {
            $call = $calls->get((int) $entry->reference_id);
            $minute = preg_match('/:minute:(\d+):earning\z/', (string) $entry->idempotency_key, $matches) === 1 ? (int) $matches[1] : null;

            return [
                'type' => $call?->type ?? 'call',
                'interaction_reference' => 'call:'.$entry->reference_id.($minute !== null ? ':minute:'.$minute : ''),
                'coins_consumed' => $call ? (int) $call->rate_coins_per_minute : null,
                'commission_percentage' => $call?->commission_percentage,
                'host_earnings' => $signed,
                'status' => 'finalized',
            ] + $resource;
        }

        if ($entry->reference_type === HostEarningsService::GIFT_EARNING) {
            $call = $calls->get((int) $entry->reference_id);
            $giftId = preg_match('/:gift:(\d+):earning\z/', (string) $entry->idempotency_key, $matches) === 1 ? (int) $matches[1] : null;
            $gift = $giftId !== null ? $gifts->get($giftId) : null;

            return [
                'type' => 'gift',
                'interaction_reference' => 'call:'.$entry->reference_id.($giftId !== null ? ':gift:'.$giftId : ''),
                'coins_consumed' => $gift ? (int) $gift->coins : null,
                'gift' => $gift ? ['name' => $gift->gift_name ?? 'Coins gift', 'image_url' => GiftImage::url($gift->gift_image_path)] : null,
                'commission_percentage' => $call?->commission_percentage,
                'host_earnings' => $signed,
                'status' => 'finalized',
            ] + $resource;
        }

        if (in_array($entry->reference_type, ['call_earning_recovery', 'call_grace_earning_recovery', 'call_earning_receivable_recovery'], true)) {
            $call = $calls->get((int) $entry->reference_id);
            $minute = preg_match('/:minute:(\d+):earning:reversal\z/', (string) $entry->idempotency_key, $matches) === 1 ? (int) $matches[1] : null;

            return [
                'type' => $call?->type ?? 'call',
                'interaction_reference' => 'call:'.$entry->reference_id.($minute !== null ? ':minute:'.$minute : ''),
                'host_earnings' => $signed,
                'refund_or_reversal_adjustment' => $signed,
                'status' => 'finalized',
            ] + $resource;
        }

        if ($entry->reference_type === HostEarningsService::CHAT_EARNING) {
            $grant = $grants->get((int) $entry->reference_id);
            $snapshot = $grant ? json_decode((string) $grant->plan_snapshot, true) : null;

            return [
                'type' => 'chat',
                'interaction_reference' => 'chat-extension:'.$entry->reference_id,
                'coins_consumed' => $grant ? (int) $grant->coins_charged : null,
                'commission_percentage' => is_array($snapshot) && isset($snapshot['commission_percentage']) ? (string) $snapshot['commission_percentage'] : null,
                'host_earnings' => $signed,
                'status' => 'finalized',
            ] + $resource;
        }

        return $resource;
    }

    private function privateJson(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    private function payoutResource(HostPayoutAccount $account): array
    {
        return [
            'id' => $account->getKey(),
            'bank_name' => $account->bank_name,
            'account_holder_name' => $account->account_holder_name,
            'masked_account_number' => '••••'.str_pad($account->account_number_last4, 4, '•', STR_PAD_LEFT),
            'ifsc_code' => $account->ifsc_code,
            'verification_status' => $account->verification_status,
            'verified_at' => $account->verified_at?->toIso8601String(),
        ];
    }

    private function withdrawalResource(WithdrawalRequest $withdrawal): array
    {
        $money = static fn (int $paise): string => intdiv($paise, 100).'.'.str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);
        $bps = (int) $withdrawal->service_fee_bps;

        return [
            'id' => $withdrawal->getKey(),
            'reference' => $withdrawal->request_reference,
            // `amount` is the gross amount taken from her balance; `net_amount` is what is transferred to her.
            'amount' => $money((int) $withdrawal->amount_minor),
            'gross_amount' => $money((int) $withdrawal->amount_minor),
            'service_fee_percent' => sprintf('%d.%02d', intdiv($bps, 100), $bps % 100),
            'service_fee_amount' => $money($withdrawal->serviceFeeMinor()),
            'handling_charge_amount' => $money($withdrawal->handlingChargeMinor()),
            'net_amount' => $money($withdrawal->netPayableMinor()),
            'fee_applied' => $withdrawal->serviceFeeMinor() + $withdrawal->handlingChargeMinor() > 0,
            'currency' => $withdrawal->currency,
            'status' => $withdrawal->status,
            'requested_at' => $withdrawal->requested_at?->toIso8601String(),
            // Informational only (snapshot taken at creation: request date + payout days then); it never blocks or expires the request.
            'suggested_payout_at' => ($withdrawal->suggested_payout_at ?? $withdrawal->requested_at?->copy()->addDays(app(EarningsMaturationService::class)->holdDays()))?->toIso8601String(),
            'processed_at' => $withdrawal->reviewed_at?->toIso8601String(),
            'completed_at' => $withdrawal->completed_at?->toIso8601String(),
            'cancelled_at' => $withdrawal->cancelled_at?->toIso8601String(),
            'settlement_reference' => $withdrawal->settlement_reference,
            'payout_method' => $withdrawal->payoutDetails ? [
                'bank_name' => $withdrawal->payoutDetails->bank_name,
                'masked_account_number' => '••••'.substr($withdrawal->payoutDetails->account_number, -4),
            ] : null,
            // Only the admin's note written for the host; the internal review_reason never leaves the admin panel.
            'host_message' => in_array($withdrawal->status, ['rejected', 'failed'], true) ? $withdrawal->host_message : null,
            'rejection_reason' => $withdrawal->status === 'rejected' ? $withdrawal->host_message : null,
            'can_cancel' => $withdrawal->status === 'pending',
        ];
    }
}
