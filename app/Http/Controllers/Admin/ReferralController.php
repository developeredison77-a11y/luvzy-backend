<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminReferralActionRequest;
use App\Http\Requests\Admin\AdminReferralIndexRequest;
use App\Http\Requests\Admin\UpdateReferralSettingsRequest;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEarningHold;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\LikeSearch;
use App\Services\Admin\ReferralAdminPresenter;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralRewardService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ReferralController extends Controller
{
    private const REJECTIONS = [
        ReferralActionRejected::NOT_PENDING_REVIEW => 'This reward is no longer waiting for review. Reload the page to see its current state.',
        ReferralActionRejected::NO_LONGER_QUALIFIES => 'The friend no longer has enough counted payments to reach the threshold (a refund, dispute or pending refund changed the total), so the reward cannot be approved. Reject it instead if it should not be paid.',
        ReferralActionRejected::NO_OPEN_CASE => 'This reward has no open case.',
        ReferralActionRejected::EVALUATION_DEFERRED => 'The payment mode could not be determined right now, so the payments cannot be checked. Try again once Razorpay is configured.',
        ReferralActionRejected::WALLET_INACTIVE => "The referrer's coin wallet is inactive, so coins cannot be credited.",
        ReferralActionRejected::RELEASE_NEEDS_PAYOUT_APPROVER => 'Resolving this case releases held host earnings, so it needs the withdrawal approval permission. Ask an administrator who can approve withdrawals to resolve it.',
        ReferralActionRejected::RESOLVE_OPEN_DISPUTE_NEEDS_PAYOUT_APPROVER => "This case's payment dispute is still open; resolving it needs a payout approver (withdrawals.approve).",
        ReferralActionRejected::REFERRER_NOT_ELIGIBLE => 'The referrer is not an active boy account, or the friend is not a boy account, so the reward cannot be approved. Reject it instead if it should not be paid.',
    ];

    public function index(AdminReferralIndexRequest $request, ReferralAdminPresenter $presenter): Response
    {
        $filters = $request->filters();
        $admin = $request->user('admin');
        $settings = ReferralSetting::current();

        $sort = $filters['sort'] ?? 'created_at';
        $referrals = Referral::query()
            ->with(['code:id,code,is_active', 'referrer:id,name,phone_number,status', 'referred:id,name,phone_number,status', 'reward'])
            ->tap(fn (Builder $query) => $this->applyFilters($query, $filters))
            ->orderBy($sort, ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20))->withQueryString()
            ->through(fn (Referral $referral): array => $presenter->row($referral, (int) $settings->threshold_minor));

        return Inertia::render('Admin/Referrals/Index', [
            'referrals' => $referrals,
            'filters' => $filters,
            'metrics' => $presenter->metrics(),
            'settings' => $presenter->settings($settings),
            'can' => ['settings' => $admin->hasPermission('referrals.settings.manage')],
        ]);
    }

    public function show(Request $request, Referral $referral, ReferralAdminPresenter $presenter): Response
    {
        return Inertia::render('Admin/Referrals/Show', $presenter->detail($referral, $request->user('admin')));
    }

    public function review(AdminReferralActionRequest $request, Referral $referral, ReferralRewardService $rewards, AdminAuditService $audit): RedirectResponse
    {
        $this->run(fn () => $rewards->markReviewed($referral, $request->user('admin'), $request->note()));
        $audit->record($request, 'referrals.reviewed', 'succeeded', $request->user('admin'), Referral::class, $referral->id, $request->note());

        return back()->with('success', 'Referral marked as reviewed.');
    }

    public function note(AdminReferralActionRequest $request, Referral $referral, ReferralRewardService $rewards, AdminAuditService $audit): RedirectResponse
    {
        $rewards->addNote($referral, $request->user('admin'), (string) $request->note());
        $audit->record($request, 'referrals.note.added', 'succeeded', $request->user('admin'), Referral::class, $referral->id, $request->note());

        return back()->with('success', 'Note added.');
    }

    public function approve(AdminReferralActionRequest $request, ReferralReward $reward, ReferralRewardService $rewards, AdminAuditService $audit): RedirectResponse
    {
        $before = $this->rewardSnapshot($reward);
        $updated = $this->run(
            fn () => $rewards->approve($reward, $request->user('admin'), (string) $request->note()),
            fn (string $code) => $audit->record($request, 'referrals.reward.approved', 'failed', $request->user('admin'), ReferralReward::class, $reward->id, $request->note(), $before, ['refused' => $code]),
        );
        $audit->record($request, 'referrals.reward.approved', 'succeeded', $request->user('admin'), ReferralReward::class, $reward->id, $request->note(), $before, $this->rewardSnapshot($updated) + [
            'credit_ledger_entry_id' => $updated->credit_ledger_entry_id,
            'credited_at' => $updated->credited_at?->toIso8601String(),
        ]);

        return back()->with('success', 'Reward approved and credited to the referrer.');
    }

    /** Reject = the stored `void` action: no money moves and the reward is final. */
    public function void(AdminReferralActionRequest $request, ReferralReward $reward, ReferralRewardService $rewards, AdminAuditService $audit): RedirectResponse
    {
        $before = $this->rewardSnapshot($reward);
        $updated = $this->run(
            fn () => $rewards->void($reward, $request->user('admin'), (string) $request->note()),
            fn (string $code) => $audit->record($request, 'referrals.reward.voided', 'failed', $request->user('admin'), ReferralReward::class, $reward->id, $request->note(), $before, ['refused' => $code]),
        );
        $audit->record($request, 'referrals.reward.voided', 'succeeded', $request->user('admin'), ReferralReward::class, $reward->id, $request->note(), $before, $this->rewardSnapshot($updated) + [
            'voided_at' => $updated->voided_at?->toIso8601String(),
        ]);

        return back()->with('success', 'Reward rejected. It will not be paid and no coins were credited.');
    }

    /**
     * What the audit log keeps about a reward decision: ids, state, the reasons it was waiting and the counted amount.
     *
     * @return array<string, mixed>
     */
    private function rewardSnapshot(ReferralReward $reward): array
    {
        return [
            'status' => $reward->status,
            'coins' => $reward->coins,
            'referral_id' => $reward->referral_id,
            'referrer_user_id' => $reward->referrer_user_id,
            'hold_reasons' => array_values($reward->hold_reasons ?? []),
            'play_qualified' => (bool) $reward->play_qualified,
            'qualifying_minor' => (int) $reward->qualifying_minor,
        ];
    }

    public function resolveCase(AdminReferralActionRequest $request, ReferralReward $reward, ReferralRewardService $rewards, AdminAuditService $audit): RedirectResponse
    {
        $activeHolds = ReferralEarningHold::query()->where('referral_reward_id', $reward->id)->where('status', ReferralEarningHold::ACTIVE)->get(['id', 'held_paise']);
        $before = ['case_status' => $reward->case_status, 'case_reason' => $reward->case_reason, 'active_hold_ids' => $activeHolds->pluck('id')->all(), 'active_held_paise' => (int) $activeHolds->sum('held_paise')];
        $releasedIds = [];
        $updated = $this->run(function () use ($rewards, $reward, $request, &$releasedIds) {
            return $rewards->resolveCase($reward, $request->user('admin'), (string) $request->note(), $releasedIds);
        });
        // Exactly the holds the service released in its transaction (not a guess from the pre-read above).
        $released = $releasedIds === [] ? collect() : ReferralEarningHold::query()->whereIn('id', $releasedIds)->get(['id', 'held_paise']);
        $audit->record($request, 'referrals.case.resolved', 'succeeded', $request->user('admin'), ReferralReward::class, $reward->id, $request->note(), $before, ['case_status' => $updated->case_status, 'released_hold_ids' => $released->pluck('id')->all(), 'released_paise' => (int) $released->sum('held_paise')]);

        return back()->with('success', 'Case resolved. No coins were moved.');
    }

    public function setCodeActive(AdminReferralActionRequest $request, ReferralCode $code, ReferralRewardService $rewards, AdminAuditService $audit): RedirectResponse
    {
        $active = $request->boolean('active');
        $before = ['is_active' => (bool) $code->is_active];
        $this->run(fn () => $rewards->setCodeActive($code, $request->user('admin'), $active, $request->note()));
        $audit->record($request, $active ? 'referrals.code.enabled' : 'referrals.code.disabled', 'succeeded', $request->user('admin'), ReferralCode::class, $code->id, $request->note(), $before, ['is_active' => $active]);

        return back()->with('success', $active ? 'Referral code enabled.' : 'Referral code disabled. Existing referrals are kept; new sign-ups with it are refused.');
    }

    public function updateSettings(UpdateReferralSettingsRequest $request, ReferralAdminPresenter $presenter, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        DB::transaction(function () use ($request, $presenter, $audit, $admin): void {
            $row = ReferralSetting::query()->lockForUpdate()->find(ReferralSetting::ROW_ID) ?? ReferralSetting::current();
            $before = $presenter->settings($row);
            $row->fill($request->validated())->forceFill(['updated_by_admin_id' => $admin->getKey()])->save();
            $audit->record($request, 'referrals.settings.updated', 'succeeded', $admin, ReferralSetting::class, ReferralSetting::ROW_ID, 'Referral settings updated.', $before, $presenter->settings($row->refresh()));
        });

        return back()->with('success', 'Referral settings saved. They apply to rewards decided from now on.');
    }

    /** Runs a service action and turns a refused one into a 422 validation error with a clear message. */
    private function run(Closure $action, ?Closure $onRejected = null): mixed
    {
        try {
            return $action();
        } catch (ReferralActionRejected $rejected) {
            if ($onRejected !== null) {
                // After the service transaction rolled back: a refused attempt leaves an audit row, never a state change.
                $onRejected($rejected->reason);
            }

            throw ValidationException::withMessages(['referral' => self::REJECTIONS[$rejected->reason] ?? 'This action is not allowed in the current state.']);
        }
    }

    /** @param array<string, mixed> $filters */
    private function applyFilters(Builder $query, array $filters): void
    {
        $query
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('referrals.status', $status))
            ->when($filters['reward_status'] ?? null, function (Builder $q, string $status): void {
                $status === 'none'
                    ? $q->whereDoesntHave('reward')
                    : $q->whereHas('reward', fn (Builder $reward) => $reward->where('status', $status));
            })
            ->when(($filters['open_case'] ?? null) !== null && filter_var($filters['open_case'], FILTER_VALIDATE_BOOLEAN), fn (Builder $q) => $q->whereHas('reward', fn (Builder $reward) => $reward->where('case_status', ReferralReward::CASE_OPEN)))
            ->when(($filters['suspicious'] ?? null) !== null && filter_var($filters['suspicious'], FILTER_VALIDATE_BOOLEAN), fn (Builder $q) => $q->where('referrals.suspicious', true))
            ->when(($filters['play_qualified'] ?? null) !== null && filter_var($filters['play_qualified'], FILTER_VALIDATE_BOOLEAN), fn (Builder $q) => $q->whereHas('reward', fn (Builder $reward) => $reward->where('play_qualified', true)))
            ->when($filters['from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('referrals.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $q, string $date) => $q->whereDate('referrals.created_at', '<=', $date))
            ->when($filters['search'] ?? null, function (Builder $q, string $search): void {
                $q->where(function (Builder $inner) use ($search): void {
                    $inner->whereHas('code', fn (Builder $code) => LikeSearch::where($code, 'code', strtoupper($search)))
                        ->orWhereHas('referrer', fn (Builder $user) => $this->matchUser($user, $search))
                        ->orWhereHas('referred', fn (Builder $user) => $this->matchUser($user, $search));
                });
            });
    }

    private function matchUser(Builder $user, string $search): void
    {
        $user->where(function (Builder $inner) use ($search): void {
            LikeSearch::where($inner, 'name', $search);
            LikeSearch::where($inner, 'phone_number', $search, true);
        });
    }
}
