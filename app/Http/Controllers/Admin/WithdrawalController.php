<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Events\MemberPageUpdated;
use App\Http\Controllers\Admin\Concerns\RefusesDeletedMembers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWithdrawalIndexRequest;
use App\Http\Requests\Admin\StoreWithdrawalPaymentProofRequest;
use App\Http\Requests\Admin\UpdatePayoutAccountVerificationRequest;
use App\Http\Requests\Admin\UpdateWithdrawalSettlementRequest;
use App\Http\Requests\Admin\UpdateWithdrawalStatusRequest;
use App\Models\HostPayoutAccount;
use App\Models\ReferralEarningHold;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalPaymentProof;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest as Withdrawal;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\ReferralHoldPresenter;
use App\Services\Admin\WithdrawalPaymentProofService;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Admin\WithdrawalRiskPresenter;
use App\Services\HostWithdrawalService;
use App\Services\Wallet\EarningsMaturationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class WithdrawalController extends Controller
{
    use RefusesDeletedMembers;

    public function index(AdminWithdrawalIndexRequest $request): Response
    {
        $filters = $request->filters();
        $query = Withdrawal::query()
            ->when($filters['status'] ?? null, fn ($builder, string $status) => $builder->where('status', $status))
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $builder->where(static function ($nested) use ($search): void {
                    if (ctype_digit($search)) {
                        $nested->where('id', (int) $search)->orWhere('user_id', (int) $search);
                    } else {
                        $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                        $nested->where('request_reference', 'like', '%'.$term.'%');
                    }
                });
            })
            ->when($filters['from'] ?? null, fn ($builder, string $from) => $builder->where('requested_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($builder, string $to) => $builder->where('requested_at', '<=', Carbon::parse($to)->endOfDay()));

        $sorts = ['requested_at' => 'requested_at', 'amount_minor' => 'amount_minor', 'status' => 'status'];
        $payoutDays = app(EarningsMaturationService::class)->holdDays();
        $page = (clone $query)->with('user:id,name')->withExists('paymentProofs')->orderBy($sorts[$filters['sort'] ?? 'requested_at'], $filters['direction'] ?? 'desc')
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString();
        // One grouped query per page: paise of each host's earnings held for referral cases.
        $hostIds = $page->getCollection()->pluck('user_id')->filter()->unique()->values()->all();
        $heldByHost = $hostIds === [] ? collect() : ReferralEarningHold::query()->whereIn('host_user_id', $hostIds)->where('status', ReferralEarningHold::ACTIVE)
            ->selectRaw('host_user_id, SUM(held_paise) as held')->groupBy('host_user_id')->pluck('held', 'host_user_id');
        $cancelled = $this->cancelledCounts($hostIds);
        $risk = app(WithdrawalRiskPresenter::class);
        $rows = $page
            ->through(fn (Withdrawal $withdrawal): array => [
                'referralHeldMinor' => (int) ($withdrawal->user_id !== null ? $heldByHost->get($withdrawal->user_id, 0) : 0),
                'hostCancelledLast30Days' => (int) ($withdrawal->user_id !== null ? ($cancelled[$withdrawal->user_id] ?? 0) : 0),
                // Funding-risk warnings (the approval needs an acknowledgement): the cheap form (no reward-coin ledger walks), for open requests only.
                'fundingRiskFlags' => $withdrawal->status === 'pending' && $withdrawal->user_id !== null ? count($risk->panel((int) $withdrawal->user_id, false)['flags']) : 0,
                'id' => $withdrawal->id,
                'reference' => $withdrawal->request_reference,
                'userId' => $withdrawal->user_id,
                'amountMinor' => $withdrawal->amount_minor,
                'currency' => $withdrawal->currency,
                'status' => $withdrawal->status,
                'requestedAt' => $withdrawal->requested_at?->toISOString(),
                'suggestedPayoutAt' => ($withdrawal->suggested_payout_at ?? $withdrawal->requested_at?->copy()->addDays($payoutDays))?->toISOString(),
                'hasPaymentProof' => (bool) $withdrawal->payment_proofs_exists,
                ...$this->payoutBreakdown($withdrawal),
            ]);

        $summary = Withdrawal::query()->selectRaw('status, COUNT(*) as requests, SUM(amount_minor) as amount_minor, SUM(COALESCE(net_payable_minor, amount_minor)) as net_minor')->groupBy('status')->get();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $daily = Withdrawal::query()->selectRaw('DATE(requested_at) as day, status, COUNT(*) as requests')
            ->whereBetween('requested_at', [$from, $to])->groupBy('day', 'status')->get()
            ->keyBy(static fn ($row): string => $row->day.'|'.$row->status);
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $day = $date->toDateString();
            $trend[] = ['date' => $day, 'pending' => (int) ($daily->get($day.'|pending')?->requests ?? 0), 'approved' => (int) ($daily->get($day.'|approved')?->requests ?? 0), 'rejected' => (int) ($daily->get($day.'|rejected')?->requests ?? 0)];
        }

        return Inertia::render('Admin/Withdrawals/Index', [
            'withdrawals' => $rows,
            'payoutTargetDays' => $payoutDays,
            'filters' => $filters,
            'analytics' => [
                'summary' => $summary->map(static fn ($row): array => ['status' => $row->status, 'requests' => (int) $row->requests, 'amountMinor' => (int) $row->amount_minor, 'netMinor' => (int) $row->net_minor]),
                'trend' => $trend,
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            ],
            'can' => [
                'approve' => $request->user('admin')->hasPermission('withdrawals.approve'),
            ],
        ]);
    }

    public function show(AdminWithdrawalIndexRequest $request, Withdrawal $withdrawal, ReferralHoldPresenter $holdPresenter, WithdrawalRiskPresenter $risk, HostWithdrawalService $hostWithdrawals): Response
    {
        $admin = $request->user('admin');
        $withdrawal->load(['user:id,name', 'reviewer:id,name', 'histories.actor:id,name', 'payoutAccount', 'paymentProofs' => static fn ($proofs) => $proofs->orderBy('id'), 'paymentProofs.uploader:id,name']);
        // The files are only offered to an admin who may pay; others see that a proof exists.
        $canPay = $admin->hasPermission('withdrawals.execute');
        // A refund or chargeback that paid this host puts her earnings on hold: warn before anyone pays her.
        $host = $withdrawal->user_id !== null ? User::query()->with('profile')->find($withdrawal->user_id, ['id', 'earnings_held_at', 'earnings_hold_reason']) : null;

        $referralHolds = null;
        $riskPanel = null;
        $payoutMismatch = in_array($withdrawal->status, ['pending', 'approved'], true) && $withdrawal->payoutAccount !== null ? $risk->payoutMismatch($withdrawal, $withdrawal->payoutAccount) : null;
        if ($withdrawal->user_id !== null) {
            $hostUser = User::query()->find($withdrawal->user_id);
            $holdRows = ReferralEarningHold::query()->where('host_user_id', $withdrawal->user_id)->where('status', ReferralEarningHold::ACTIVE)->orderBy('id')->get();
            $released = ReferralEarningHold::query()->where('host_user_id', $withdrawal->user_id)->where('status', ReferralEarningHold::RELEASED)->orderByDesc('released_at')->orderByDesc('id')->limit(10)->get();
            if ($hostUser !== null && ($holdRows->isNotEmpty() || $released->isNotEmpty())) {
                $position = $hostWithdrawals->referralHoldPosition($hostUser, $withdrawal, false);
                $balance = (int) WalletAccount::query()->where('user_id', $withdrawal->user_id)->where('asset_type', 'earnings')->value('balance_units');
                $open = in_array($withdrawal->status, ['pending', 'approved'], true);
                $referralHolds = [
                    'summary' => [
                        'heldPaise' => $position['held'],
                        'balancePaise' => $balance,
                        'requestPaise' => (int) $withdrawal->amount_minor,
                        'approvalBlocked' => $open && $position['blocking'] > 0,
                        'blockingPaise' => $open ? $position['blocking'] : 0,
                        'uncoveredPaise' => max(0, $position['held'] - $balance),
                        // The hold set the admin saw: a payout confirmation must carry it back (the service refuses a changed set).
                        'holdIdsHash' => WithdrawalReviewService::holdIdsHash((int) $withdrawal->user_id),
                    ],
                    'holds' => $holdPresenter->rows($holdRows, $admin->hasPermission('referrals.view')),
                    'released' => $holdPresenter->rows($released, $admin->hasPermission('referrals.view')),
                ];
            }
            $riskPanel = $risk->panel((int) $withdrawal->user_id);
        }

        return Inertia::render('Admin/Withdrawals/Show', [
            'referralHolds' => $referralHolds,
            'riskPanel' => $riskPanel,
            'payoutMismatch' => $payoutMismatch,
            'withdrawal' => [
                'id' => $withdrawal->id,
                'reference' => $withdrawal->request_reference,
                'userId' => $withdrawal->user_id,
                'amountMinor' => $withdrawal->amount_minor,
                'currency' => $withdrawal->currency,
                'status' => $withdrawal->status,
                'requestedAt' => $withdrawal->requested_at?->toISOString(),
                'suggestedPayoutAt' => ($withdrawal->suggested_payout_at ?? $withdrawal->requested_at?->copy()->addDays(app(EarningsMaturationService::class)->holdDays()))?->toISOString(),
                'payoutTargetDays' => app(EarningsMaturationService::class)->holdDays(),
                'reviewedAt' => $withdrawal->reviewed_at?->toISOString(),
                'reviewReason' => $withdrawal->review_reason,
                'reviewer' => $withdrawal->reviewer?->name,
                'completedAt' => $withdrawal->completed_at?->toISOString(),
                'settlementReference' => $withdrawal->settlement_reference,
                'hostMessage' => $withdrawal->host_message,
                'cancelledAt' => $withdrawal->cancelled_at?->toISOString(),
                ...$this->payoutBreakdown($withdrawal),
                'hasPaymentProof' => $withdrawal->paymentProofs->isNotEmpty(),
                'paymentProofId' => $withdrawal->payment_proof_id,
                'paymentProofs' => $withdrawal->paymentProofs->map(static function (WithdrawalPaymentProof $proof) use ($withdrawal, $canPay): array {
                    $parameters = ['withdrawal' => $withdrawal->getKey(), 'proof' => $proof->getKey()];

                    return [
                        'id' => $proof->getKey(),
                        'uploadedAt' => $proof->created_at?->toISOString(),
                        'uploadedBy' => $proof->uploader?->name ?? 'Removed administrator',
                        'sizeBytes' => $proof->size_bytes,
                        'mime' => $proof->mime,
                        'note' => $proof->note,
                        'isSettlementProof' => $withdrawal->payment_proof_id === $proof->getKey(),
                    ] + ($canPay ? [
                        'viewUrl' => route('admin.withdrawals.payment-proofs.show', $parameters, false),
                        'downloadUrl' => route('admin.withdrawals.payment-proofs.download', $parameters, false),
                    ] : []);
                })->values(),
                'hostCancelledLast30Days' => $withdrawal->user_id !== null ? ($this->cancelledCounts([(int) $withdrawal->user_id])[(int) $withdrawal->user_id] ?? 0) : 0,
                'hostAgeHold' => $host !== null && ! $host->meetsAgeRule(),
                'hostEarningsHeldAt' => $host?->earnings_held_at?->toISOString(),
                'hostEarningsHoldReason' => $host?->earnings_held_at !== null ? $host->earnings_hold_reason : null,
                'payoutAccount' => $withdrawal->payoutAccount ? [
                    'id' => $withdrawal->payoutAccount->getKey(),
                    'bankName' => $withdrawal->payoutAccount->bank_name,
                    'last4' => $withdrawal->payoutAccount->account_number_last4,
                    'verificationStatus' => $withdrawal->payoutAccount->verification_status,
                    'verifiedAt' => $withdrawal->payoutAccount->verified_at?->toISOString(),
                    'updatedAt' => $withdrawal->payoutAccount->updated_at?->toISOString(),
                ] : null,
                'history' => $withdrawal->histories->map(static fn ($history): array => [
                    'from' => $history->from_status,
                    'to' => $history->to_status,
                    'reason' => $history->reason,
                    // Only the request and a host cancel are written without an admin; any other row lost its admin.
                    'actor' => $history->admin_user_id === null && ($history->from_status === null || $history->to_status === 'cancelled')
                        ? 'Host'
                        : ($history->actor?->name ?? 'Removed administrator'),
                    'createdAt' => $history->created_at?->toISOString(),
                ]),
            ],
            'filters' => $request->filters(),
            'can' => ['review' => $request->user('admin')->hasPermission('withdrawals.review'), 'approve' => $request->user('admin')->hasPermission('withdrawals.approve'), 'execute' => $canPay],
        ]);
    }

    public function payoutDetails(Request $request, Withdrawal $withdrawal, AdminAuditService $audit): JsonResponse
    {
        // Pending for the reviewer, approved for the payer admin who must see the bank details to make the transfer.
        abort_unless(in_array($withdrawal->status, ['pending', 'approved'], true), 409);

        $details = WithdrawalPayoutDetails::query()
            ->where('withdrawal_request_id', $withdrawal->getKey())
            ->firstOrFail();

        $audit->record(
            $request,
            'withdrawals.payout_details_viewed',
            'succeeded',
            $request->user('admin'),
            Withdrawal::class,
            $withdrawal->getKey(),
        );

        return response()->json([
            'payoutDetails' => [
                'accountHolderName' => $details->account_holder_name,
                'bankName' => $details->bank_name,
                'accountNumber' => $details->account_number,
                'ifscCode' => $details->ifsc_code,
                'isDemo' => $details->is_demo,
            ],
        ])->header('Cache-Control', 'private, no-store, max-age=0')->header('Pragma', 'no-cache');
    }

    /** Verify (or withdraw the verification of) a host's payout account. Withdrawals are only accepted to verified accounts. */
    public function updatePayoutVerification(UpdatePayoutAccountVerificationRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $this->refuseDeleted($user);
        $admin = $request->user('admin');
        $status = $request->string('verification_status')->toString();
        $reason = $request->string('reason')->trim()->toString();

        DB::transaction(function () use ($request, $user, $audit, $admin, $status, $reason): void {
            $account = HostPayoutAccount::query()->where('user_id', $user->getKey())->lockForUpdate()->first();
            if (! $account) {
                throw ValidationException::withMessages(['verification_status' => 'This host has not saved a payout account.']);
            }
            if ($account->updated_at === null || $account->updated_at->getTimestamp() !== Carbon::parse($request->string('expected_updated_at')->toString())->getTimestamp()) {
                throw ValidationException::withMessages(['expected_updated_at' => 'The payout account changed after you opened this page. Reload and review the details again.']);
            }
            if ($account->verification_status === $status) {
                throw ValidationException::withMessages(['verification_status' => 'The payout account is already '.($status === 'verified' ? 'verified' : 'unverified').'.']);
            }

            $before = ['verification_status' => $account->verification_status, 'verified_by_admin_id' => $account->verified_by_admin_id];
            $account->forceFill([
                'verification_status' => $status,
                'verified_at' => $status === 'verified' ? now() : null,
                'verified_by_admin_id' => $status === 'verified' ? $admin->getKey() : null,
            ])->save();
            DB::table('host_payout_account_audits')->insert([
                'host_payout_account_id' => $account->getKey(),
                'user_id' => $user->getKey(),
                'action' => $status === 'verified' ? 'verified' : 'unverified',
                'changed_fields' => json_encode(['verification_status'], JSON_THROW_ON_ERROR),
                'admin_user_id' => $admin->getKey(),
                'reason' => $reason,
                'created_at' => now(),
            ]);
            $audit->record(
                $request,
                $status === 'verified' ? 'payout_accounts.verified' : 'payout_accounts.unverified',
                'succeeded',
                $admin,
                HostPayoutAccount::class,
                $account->getKey(),
                $reason,
                $before,
                ['verification_status' => $status, 'verified_by_admin_id' => $account->verified_by_admin_id],
            );
        });
        $this->refreshHostPages((int) $user->getKey());

        return back()->with('success', $status === 'verified' ? 'Payout account verified. The host can now request withdrawals to it.' : 'Payout account verification withdrawn.');
    }

    public function updateSettlement(UpdateWithdrawalSettlementRequest $request, Withdrawal $withdrawal, WithdrawalReviewService $service): RedirectResponse
    {
        $settled = $service->settle(
            $request,
            $request->user('admin'),
            $withdrawal,
            $request->string('status')->toString(),
            $request->string('reason')->trim()->toString(),
            $request->input('settlement_reference'),
            $this->hostMessage($request->validated('host_message')),
            $request->boolean('acknowledge_earnings_hold'),
            $request->validated('expected_earnings_held_at'),
            $request->boolean('acknowledge_referral_hold'),
            $request->validated('expected_referral_held_minor') === null ? null : (int) $request->validated('expected_referral_held_minor'),
            $request->validated('expected_referral_hold_ids_hash'),
            $request->boolean('acknowledge_age_hold'),
            $request->validated('payment_proof_id') === null ? null : (int) $request->validated('payment_proof_id'),
        );
        $this->refreshHostPages($settled->user_id === null ? null : (int) $settled->user_id);

        return back()->with('success', $settled->status === 'completed'
            ? 'Payout recorded as paid. The reference is stored on the request.'
            : 'Payout recorded as failed. The held amount is back in the host\'s available balance.');
    }

    public function storePaymentProof(StoreWithdrawalPaymentProofRequest $request, Withdrawal $withdrawal, WithdrawalPaymentProofService $proofs): RedirectResponse
    {
        $proofs->upload($request, $request->user('admin'), $withdrawal, $request->file('proof'), $request->string('note')->trim()->toString());

        return back()->with('success', 'Payment proof uploaded. The withdrawal is not marked paid yet.');
    }

    public function showPaymentProof(Request $request, Withdrawal $withdrawal, WithdrawalPaymentProof $proof, WithdrawalPaymentProofService $proofs): BinaryFileResponse
    {
        return $proofs->serve($request, $request->user('admin'), $withdrawal, $proof, false);
    }

    public function downloadPaymentProof(Request $request, Withdrawal $withdrawal, WithdrawalPaymentProof $proof, WithdrawalPaymentProofService $proofs): BinaryFileResponse
    {
        return $proofs->serve($request, $request->user('admin'), $withdrawal, $proof, true);
    }

    /** The host's open app and website refetch these; a broadcast failure never fails the admin action. */
    private function refreshHostPages(?int $hostId): void
    {
        if ($hostId === null) {
            return;
        }

        try {
            event(new MemberPageUpdated($hostId, ['earnings', 'wallet', 'home', 'notifications']));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Gross, fee and net of a request, for the list and the detail page.
     *
     * @return array<string, mixed>
     */
    private function payoutBreakdown(Withdrawal $withdrawal): array
    {
        return [
            'hostName' => $withdrawal->user?->name,
            'grossMinor' => $withdrawal->amount_minor,
            'serviceFeeBps' => (int) $withdrawal->service_fee_bps,
            'serviceFeeMinor' => $withdrawal->serviceFeeMinor(),
            'handlingChargeMinor' => $withdrawal->handlingChargeMinor(),
            'netPayableMinor' => $withdrawal->netPayableMinor(),
            'feeRecorded' => $withdrawal->feeRecorded(),
        ];
    }

    /**
     * Withdrawal requests each host cancelled in the last 30 days (display only: create-and-cancel churn).
     *
     * @param  list<int>  $hostIds
     * @return array<int, int>
     */
    private function cancelledCounts(array $hostIds): array
    {
        if ($hostIds === []) {
            return [];
        }

        return Withdrawal::query()->whereIn('user_id', $hostIds)->where('status', 'cancelled')
            ->whereRaw('COALESCE(cancelled_at, updated_at) >= ?', [now()->subDays(30)])
            ->selectRaw('user_id, COUNT(*) as cancelled')->groupBy('user_id')->pluck('cancelled', 'user_id')->map(fn ($count): int => (int) $count)->all();
    }

    /** Trimmed note for the host; blank counts as none. */
    private function hostMessage(mixed $value): ?string
    {
        $message = is_string($value) ? trim($value) : '';

        return $message === '' ? null : $message;
    }

    public function updateStatus(UpdateWithdrawalStatusRequest $request, Withdrawal $withdrawal, WithdrawalReviewService $service): RedirectResponse
    {
        $reviewed = $service->transition($request, $request->user('admin'), $withdrawal, $request->string('status')->toString(), $request->string('reason')->trim()->toString(), $this->hostMessage($request->validated('host_message')), $request->boolean('acknowledge_funding_risk'), $request->boolean('acknowledge_payout_mismatch'), $request->validated('seen_funding_flags'));
        $this->refreshHostPages($reviewed->user_id === null ? null : (int) $reviewed->user_id);

        return back()->with('success', 'Withdrawal request review recorded. No payout was initiated.');
    }
}
