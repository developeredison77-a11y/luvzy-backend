<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWithdrawalIndexRequest;
use App\Http\Requests\Admin\UpdatePayoutAccountVerificationRequest;
use App\Http\Requests\Admin\UpdateWithdrawalSettlementRequest;
use App\Http\Requests\Admin\UpdateWithdrawalStatusRequest;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest as Withdrawal;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\WithdrawalReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class WithdrawalController extends Controller
{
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
        $rows = (clone $query)->orderBy($sorts[$filters['sort'] ?? 'requested_at'], $filters['direction'] ?? 'desc')
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString()
            ->through(static fn (Withdrawal $withdrawal): array => [
                'id' => $withdrawal->id,
                'reference' => $withdrawal->request_reference,
                'userId' => $withdrawal->user_id,
                'amountMinor' => $withdrawal->amount_minor,
                'currency' => $withdrawal->currency,
                'status' => $withdrawal->status,
                'requestedAt' => $withdrawal->requested_at?->toISOString(),
            ]);

        $summary = Withdrawal::query()->selectRaw('status, COUNT(*) as requests, SUM(amount_minor) as amount_minor')->groupBy('status')->get();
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
            'filters' => $filters,
            'analytics' => [
                'summary' => $summary->map(static fn ($row): array => ['status' => $row->status, 'requests' => (int) $row->requests, 'amountMinor' => (int) $row->amount_minor]),
                'trend' => $trend,
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            ],
            'can' => [
                'approve' => $request->user('admin')->hasPermission('withdrawals.approve'),
            ],
        ]);
    }

    public function show(AdminWithdrawalIndexRequest $request, Withdrawal $withdrawal): Response
    {
        $withdrawal->load(['reviewer:id,name', 'histories.actor:id,name', 'payoutAccount']);

        return Inertia::render('Admin/Withdrawals/Show', [
            'withdrawal' => [
                'id' => $withdrawal->id,
                'reference' => $withdrawal->request_reference,
                'userId' => $withdrawal->user_id,
                'amountMinor' => $withdrawal->amount_minor,
                'currency' => $withdrawal->currency,
                'status' => $withdrawal->status,
                'requestedAt' => $withdrawal->requested_at?->toISOString(),
                'reviewedAt' => $withdrawal->reviewed_at?->toISOString(),
                'reviewReason' => $withdrawal->review_reason,
                'reviewer' => $withdrawal->reviewer?->name,
                'completedAt' => $withdrawal->completed_at?->toISOString(),
                'settlementReference' => $withdrawal->settlement_reference,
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
                    'actor' => $history->actor?->name ?? 'Removed administrator',
                    'createdAt' => $history->created_at?->toISOString(),
                ]),
            ],
            'filters' => $request->filters(),
            'can' => ['review' => $request->user('admin')->hasPermission('withdrawals.review'), 'approve' => $request->user('admin')->hasPermission('withdrawals.approve')],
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
        );

        return back()->with('success', $settled->status === 'completed'
            ? 'Payout recorded as paid. The reference is stored on the request.'
            : 'Payout recorded as failed. The held amount is back in the host\'s available balance.');
    }

    public function updateStatus(UpdateWithdrawalStatusRequest $request, Withdrawal $withdrawal, WithdrawalReviewService $service): RedirectResponse
    {
        $service->transition($request, $request->user('admin'), $withdrawal, $request->string('status')->toString(), $request->string('reason')->trim()->toString());

        return back()->with('success', 'Withdrawal request review recorded. No payout was initiated.');
    }
}
