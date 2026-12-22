<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PreviewCoinRevenueRequest;
use App\Http\Requests\Admin\StoreOperationalExpenseRequest;
use App\Http\Requests\Admin\UpdateCoinRevenueSettingsRequest;
use App\Http\Requests\Admin\UpdateOperationalExpenseStatusRequest;
use App\Models\CoinPackage;
use App\Models\CoinRevenueSettingRevision;
use App\Models\HostCallPlan;
use App\Models\OperationalExpense;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Admin\FinanceUsageMetricsService;
use App\Services\Admin\RevenueCalculationService;
use App\Services\Fraud\CoinMarginGuard;
use App\Services\Wallet\EarningsMaturationService;
use App\Services\Wallet\RevenueShareCalculator;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CoinRevenueController extends Controller
{
    public function index(Request $request, CoinRevenueSettingsService $settings, RevenueCalculationService $calculations, FinanceUsageMetricsService $usage): Response
    {
        $admin = $request->user('admin');
        $history = CoinRevenueSettingRevision::query()->with('updatedBy:id,name')->latest('effective_from')->latest('id')->paginate(20)->through(
            fn (CoinRevenueSettingRevision $revision): array => [
                'id' => $revision->id,
                'key' => $revision->setting_key,
                'category' => $revision->category,
                'value' => $revision->data_type === 'json' ? $settings->decode($revision) : $revision->setting_value,
                'effectiveFrom' => $revision->effective_from?->toIso8601String(),
                'active' => $revision->is_active,
                'updatedBy' => $revision->updatedBy?->name ?? 'Removed administrator',
                'reason' => $revision->change_reason,
                'createdAt' => $revision->created_at?->toIso8601String(),
            ],
        );

        $plans = HostCallPlan::query()->where('is_active', true)->orderBy('sort_order')->get()->map(fn (HostCallPlan $plan): array => [
            'id' => $plan->id,
            'name' => $plan->name,
            'chat_message_limit' => $plan->chat_message_limit,
            'chat_coins_per_package' => $plan->chat_coins_per_package,
            'audio_coins_per_minute' => $plan->audio_coins_per_minute,
            'video_coins_per_minute' => $plan->video_coins_per_minute,
            'commission_percentage' => $plan->commission_percentage,
            'chat_price_minor' => ($minor = $calculations->coinAmountMinor((int) $plan->chat_coins_per_package)) === null ? null : (string) $minor,
            'audio_price_minor' => ($minor = $calculations->coinAmountMinor((int) $plan->audio_coins_per_minute)) === null ? null : (string) $minor,
            'video_price_minor' => ($minor = $calculations->coinAmountMinor((int) $plan->video_coins_per_minute)) === null ? null : (string) $minor,
        ])->values();

        $gatewayRevision = $settings->latestRevision('gateway.razorpay');
        $audioRevision = $settings->latestRevision('agora.audio.standard');
        $videoRevision = $settings->latestRevision('agora.video.standard');
        $coinRevision = $settings->latestRevision('coin.inr_per_coin');
        $saleTaxRevision = $settings->latestRevision('tax.customer_sale_percent');
        $saleTaxBasisRevision = $settings->latestRevision('tax.customer_sale_basis');
        $gateway = $gatewayRevision ? $settings->decode($gatewayRevision) : [];
        $audio = $audioRevision ? $settings->decode($audioRevision) : [];
        $video = $videoRevision ? $settings->decode($videoRevision) : [];

        return Inertia::render('Admin/CoinRevenue/Index', [
            'settings' => [
                'currencyCode' => $settings->currentValue('finance.currency', 'INR'),
                // Same value earnings are calculated with when none is saved (RevenueShareCalculator).
                'inrPerCoin' => $settings->currentValue('coin.inr_per_coin', RevenueShareCalculator::DEFAULT_INR_PER_COIN),
                'coinsPerInr' => $calculations->coinsPerInr(),
                'coinActive' => $coinRevision?->is_active ?? false,
                'coinUpdatedBy' => $coinRevision?->updatedBy?->name ?? 'Seeder / not recorded',
                'coinUpdatedAt' => $coinRevision?->created_at?->toIso8601String(),
                'defaultHostCommissionPercent' => $settings->currentValue('finance.default_host_commission_percent', '30.00'),
                'minimumSettlementMinor' => $settings->currentValue('finance.minimum_settlement_minor', 50000),
                'earningsHoldDays' => app(EarningsMaturationService::class)->holdDays(),
                'saleTaxConfigured' => $saleTaxRevision?->is_active ?? false,
                'saleTaxPercent' => $saleTaxRevision?->setting_value ?? '',
                'saleTaxBasis' => $saleTaxBasisRevision?->setting_value ?? 'inclusive',
                'gateway' => is_array($gateway) ? $gateway : [],
                'audio' => is_array($audio) ? $audio : [],
                'video' => is_array($video) ? $video : [],
                'effectiveFrom' => now()->format('Y-m-d\TH:i'),
            ],
            'plans' => $plans,
            'expenses' => $settings->expenses()->map(static fn (OperationalExpense $expense): array => [
                'id' => $expense->id,
                'name' => $expense->name,
                'category' => $expense->category,
                'amountMinor' => (string) $expense->amount_minor,
                'currencyCode' => $expense->currency_code,
                'recurrence' => $expense->recurrence,
                'periodStart' => $expense->period_start?->toDateString(),
                'periodEnd' => $expense->period_end?->toDateString(),
                'description' => $expense->description,
                'paymentStatus' => $expense->payment_status,
                'paidAt' => $expense->paid_at?->toIso8601String(),
            ])->values(),
            'history' => $history,
            // All-time aggregates from stored purchase, call and ledger records; each block is permission-scoped.
            'reconciliation' => [
                'payments' => $admin->hasPermission('payments.view') ? $usage->payments(null, null) : null,
                'calls' => $admin->hasPermission('calls.view') ? $usage->calls(null, null) : null,
                'usage' => $admin->hasPermission('wallets.view') ? $usage->ledgerUsage(null, null) : null,
            ],
            'availability' => [
                'actualRevenue' => false,
                'actualGatewayFees' => false,
                'actualAgoraUsage' => false,
                'hostSettlements' => false,
                'profit' => false,
            ],
        ]);
    }

    public function update(UpdateCoinRevenueSettingsRequest $request, CoinRevenueSettingsService $settings, AdminAuditService $audit, CoinMarginGuard $margins): RedirectResponse
    {
        $data = $request->validated();
        $admin = $request->user('admin');
        $effectiveFrom = Carbon::parse($data['effective_from']);

        DB::transaction(function () use ($data, $settings, $audit, $request, $admin, $effectiveFrom, $margins): void {
            // Re-check the margin inside the transaction, with the plans and packs locked, so a concurrent plan or pack save cannot slip past the request check.
            // Every plan row is locked (not only the active ones): a plan activated meanwhile cannot slip past the margin check either.
            HostCallPlan::query()->lockForUpdate()->pluck('id');
            CoinPackage::query()->lockForUpdate()->pluck('id');
            $margin = $margins->assess(['inr_per_coin' => (string) $data['inr_per_coin']]);
            $needsConfirmation = $margin['needs_confirmation'];
            unset($margin['needs_confirmation']);
            if ($needsConfirmation && ! $request->boolean('confirm_negative_margin')) {
                throw ValidationException::withMessages(['confirm_negative_margin' => 'The coin economy margin changed while you were saving: this change now leaves no margin. Review it and tick "Confirm negative margin" to save it anyway.']);
            }
            $before = $settings->financialSettings();
            $settings->record('coin.inr_per_coin', 'coin_economy', $data['inr_per_coin'], 'decimal', $effectiveFrom, (bool) $data['coin_active'], $admin->id, $data['reason']);
            $settings->record('finance.currency', 'coin_economy', $data['currency_code'], 'string', $effectiveFrom, true, $admin->id, $data['reason']);
            $settings->record('finance.default_host_commission_percent', 'host_commission', $data['default_host_commission_percent'], 'decimal', $effectiveFrom, true, $admin->id, $data['reason']);
            $settings->record('finance.minimum_settlement_minor', 'host_commission', (int) $data['minimum_settlement_minor'], 'integer', $effectiveFrom, true, $admin->id, $data['reason']);
            if (array_key_exists('earnings_hold_days', $data)) {
                $settings->record(EarningsMaturationService::SETTING_DAYS, 'host_commission', (int) $data['earnings_hold_days'], 'integer', $effectiveFrom, true, $admin->id, $data['reason']);
            }
            $settings->record('tax.customer_sale_percent', 'tax', $data['sale_tax_configured'] ? $data['sale_tax_percent'] : null, 'decimal', $effectiveFrom, (bool) $data['sale_tax_configured'], $admin->id, $data['reason']);
            $settings->record('tax.customer_sale_basis', 'tax', $data['sale_tax_configured'] ? $data['sale_tax_basis'] : null, 'string', $effectiveFrom, (bool) $data['sale_tax_configured'], $admin->id, $data['reason']);
            $settings->record('gateway.razorpay', 'payment_gateway', [
                'is_active' => (bool) $data['razorpay_active'],
                'fee_percent' => $data['razorpay_fee_percent'],
                'fixed_fee_minor' => (int) $data['razorpay_fixed_fee_minor'],
                'fee_tax_percent' => $data['razorpay_fee_tax_percent'],
                'currency_code' => $data['currency_code'],
            ], 'json', $effectiveFrom, true, $admin->id, $data['reason']);
            foreach (['audio', 'video'] as $type) {
                $settings->record("agora.{$type}.standard", 'provider_cost', [
                    'is_configured' => (bool) $data["{$type}_configured"],
                    'tier' => $type === 'video' ? $data['video_tier'] : 'audio',
                    'cost_minor_per_participant_minute' => (int) ($data["{$type}_cost_minor"] ?? 0),
                    'currency_code' => $data["{$type}_currency_code"] ?? null,
                    'currency_minor_digits' => (int) $data["{$type}_currency_minor_digits"],
                    'inr_per_currency_unit' => $data["{$type}_inr_per_currency_unit"] ?? null,
                    'billable_participants' => (int) $data["{$type}_billable_participants"],
                    'exchange_rate_recorded_at' => $effectiveFrom->toIso8601String(),
                ], 'json', $effectiveFrom, true, $admin->id, $data['reason']);
            }
            $audit->record($request, 'coin_revenue.settings_updated', 'succeeded', $admin, CoinRevenueSettingRevision::class, null, $data['reason'], $before, [
                'effective_from' => $effectiveFrom->toIso8601String(),
                'scheduled_values' => array_diff_key($data, array_flip(['reason', 'effective_from'])),
            ]);
            if ($needsConfirmation) {
                $audit->record($request, 'coin_revenue.negative_margin_confirmed', 'succeeded', $admin, CoinRevenueSettingRevision::class, null, $data['reason'], null, ['confirm_negative_margin' => true, 'effective_from' => $effectiveFrom->toIso8601String(), 'inr_per_coin' => (string) $data['inr_per_coin'], 'default_host_commission_percent' => (string) $data['default_host_commission_percent']] + $margin);
            }
        });

        return back()->with('success', 'Financial settings revision saved. Existing balances and historical transactions were not changed.');
    }

    public function preview(PreviewCoinRevenueRequest $request, RevenueCalculationService $calculations): JsonResponse
    {
        return response()->json(['data' => $calculations->preview($request->validated())]);
    }

    public function storeExpense(StoreOperationalExpenseRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validated();
        $admin = $request->user('admin');
        unset($data['reason']);
        $data['created_by_admin_id'] = $admin->id;
        $data['paid_at'] = $data['payment_status'] === 'paid' ? now() : null;

        try {
            DB::transaction(function () use ($request, $audit, $admin, $data): void {
                $existing = OperationalExpense::query()->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
                if ($existing) {
                    $this->assertSameExpenseSubmission($existing, $data);

                    return;
                }

                $expense = OperationalExpense::query()->create($data);
                $audit->record($request, 'coin_revenue.expense_created', 'succeeded', $admin, OperationalExpense::class, $expense->id, $request->string('reason')->trim()->toString(), null, $expense->only(['name', 'category', 'amount_minor', 'currency_code', 'recurrence', 'period_start', 'period_end', 'payment_status']));
            });
        } catch (QueryException $exception) {
            $existing = OperationalExpense::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if (! $existing) {
                throw $exception;
            }
            $this->assertSameExpenseSubmission($existing, $data);
        }

        return back()->with('success', 'Operating expense recorded. Shared overhead does not reduce host commission.');
    }

    public function updateExpenseStatus(OperationalExpense $expense, UpdateOperationalExpenseStatusRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validated();
        $admin = $request->user('admin');

        DB::transaction(function () use ($expense, $data, $request, $audit, $admin): void {
            $locked = OperationalExpense::query()->lockForUpdate()->findOrFail($expense->id);
            $before = $locked->only(['payment_status', 'paid_at']);
            $locked->forceFill([
                'payment_status' => $data['payment_status'],
                'paid_at' => $data['payment_status'] === 'paid' ? ($locked->paid_at ?? now()) : null,
            ])->save();
            $audit->record($request, 'coin_revenue.expense_status_updated', 'succeeded', $admin, OperationalExpense::class, $locked->id, $data['reason'], $before, $locked->only(['payment_status', 'paid_at']));
        });

        return back()->with('success', 'Operating expense status updated.');
    }

    private function assertSameExpenseSubmission(OperationalExpense $expense, array $data): void
    {
        foreach (['name', 'category', 'amount_minor', 'currency_code', 'recurrence', 'period_start', 'period_end', 'description'] as $field) {
            $stored = match ($field) {
                'period_start', 'period_end' => $expense->getAttribute($field)?->toDateString(),
                default => $expense->getAttribute($field),
            };
            $submitted = $data[$field] ?? null;
            if ((string) ($stored ?? '') !== (string) ($submitted ?? '')) {
                throw ValidationException::withMessages(['idempotency_key' => 'This submission key was already used for a different expense.']);
            }
        }
    }
}
