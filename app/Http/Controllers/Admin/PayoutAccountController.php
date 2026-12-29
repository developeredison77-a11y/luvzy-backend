<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only views of the bank accounts hosts submitted, with full details. Verification stays on the existing
 * payout-account verification endpoint. Bank values never go into the audit log.
 */
final class PayoutAccountController extends Controller
{
    public function index(Request $request, AdminAuditService $audit): Response
    {
        $status = $request->validate([
            'status' => ['sometimes', 'nullable', 'in:all,pending,verified'],
        ])['status'] ?? 'pending';

        // Deleted hosts cannot be reviewed, so they never wait in the pending queue; they stay listed under All.
        $reviewable = static fn ($builder) => $builder->whereHas('user', fn ($user) => $user->where('status', '!=', User::STATUS_DELETED));
        // Latest save by the host; a decision keeps a non-host action even after its administrator row is removed.
        $submittedAt = DB::table('host_payout_account_audits')
            ->selectRaw('COALESCE(MAX(host_payout_account_audits.created_at), host_payout_accounts.created_at)')
            ->whereColumn('host_payout_account_audits.host_payout_account_id', 'host_payout_accounts.id')
            ->whereNull('admin_user_id')
            ->whereNotIn('action', ['verified', 'unverified']);

        $page = HostPayoutAccount::query()
            ->select('host_payout_accounts.*')
            ->selectSub($submittedAt, 'submitted_at')
            ->with('user:id,name,status')
            ->when($status !== 'all', fn ($builder) => $builder->where('verification_status', $status))
            ->when($status === 'pending', $reviewable)
            ->orderByRaw("CASE WHEN verification_status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $audit->record(
            $request,
            'payout_accounts.list_viewed',
            'succeeded',
            $request->user('admin'),
            HostPayoutAccount::class,
            after: ['status_filter' => $status, 'page' => $page->currentPage(), 'account_ids' => $page->getCollection()->modelKeys()],
        );

        $counts = HostPayoutAccount::query()->selectRaw('verification_status, COUNT(*) as total')->groupBy('verification_status')->pluck('total', 'verification_status');
        $pending = $reviewable(HostPayoutAccount::query()->where('verification_status', 'pending'))->count();

        return Inertia::render('Admin/PayoutAccounts/Index', [
            'accounts' => $page->through(fn (HostPayoutAccount $account): array => [
                'id' => $account->getKey(),
                'hostId' => $account->user_id,
                'hostName' => $account->user === null || $account->user->isDeleted() ? null : $account->user->name,
                'hostDeleted' => $account->user === null || $account->user->isDeleted(),
                ...$this->details($account),
                'submittedAt' => $account->submitted_at !== null ? Carbon::parse($account->submitted_at)->toISOString() : null,
                'createdAt' => $account->created_at?->toISOString(),
            ]),
            'filters' => ['status' => $status],
            'counts' => [
                'all' => (int) $counts->sum(),
                'pending' => $pending,
                'verified' => (int) $counts->get('verified', 0),
            ],
            'can' => ['viewHost' => $request->user('admin')->hasPermission('users.view')],
        ]);
    }

    public function show(Request $request, HostPayoutAccount $payoutAccount, AdminAuditService $audit): Response
    {
        $admin = $request->user('admin');
        $payoutAccount->load('user.profile');
        $host = $payoutAccount->user;
        $deleted = $host === null || $host->isDeleted();

        $audit->record(
            $request,
            'payout_accounts.viewed',
            'succeeded',
            $admin,
            HostPayoutAccount::class,
            $payoutAccount->getKey(),
        );

        $history = DB::table('host_payout_account_audits')
            ->where('host_payout_account_id', $payoutAccount->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
        $adminNames = AdminUser::query()
            ->whereIn('id', $history->pluck('admin_user_id')->push($payoutAccount->verified_by_admin_id)->filter()->unique()->values())
            ->pluck('name', 'id');

        return Inertia::render('Admin/PayoutAccounts/Show', [
            'account' => [
                'id' => $payoutAccount->getKey(),
                ...$this->details($payoutAccount),
                'verifiedBy' => $payoutAccount->verified_by_admin_id !== null ? $adminNames->get($payoutAccount->verified_by_admin_id) : null,
                'createdAt' => $payoutAccount->created_at?->toISOString(),
                'updatedAt' => $payoutAccount->updated_at?->toISOString(),
            ],
            'host' => [
                'id' => $payoutAccount->user_id,
                'deleted' => $deleted,
                'name' => $deleted ? null : $host->name,
                'accountType' => $host?->profile?->account_type,
                'status' => $host?->status,
                'isVerified' => (bool) $host?->is_verified,
                'isPaidHost' => (bool) $host?->is_paid_host,
                ...($admin->hasPermission('users.contact.view') ? ['phoneNumber' => $host?->phone_number] : []),
            ],
            // Only a host's own save and a reviewer's decision write here; a save has no admin.
            'history' => $history->map(static fn ($row): array => [
                'id' => $row->id,
                'action' => $row->action,
                'changedFields' => json_decode((string) $row->changed_fields, true) ?: [],
                'actor' => $row->admin_user_id !== null
                    ? $adminNames->get($row->admin_user_id, 'Removed administrator')
                    : (in_array($row->action, ['verified', 'unverified'], true) ? 'Removed administrator' : 'Host'),
                'reason' => $row->reason,
                'createdAt' => $row->created_at !== null ? Carbon::parse($row->created_at)->toISOString() : null,
            ])->values(),
            'can' => [
                'review' => ! $deleted && $admin->hasPermission('withdrawals.review') && $admin->hasPermission('withdrawals.approve'),
                'viewHost' => $admin->hasPermission('users.view'),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function details(HostPayoutAccount $account): array
    {
        return [
            'accountHolderName' => $account->account_holder_name,
            'bankName' => $account->bank_name,
            'accountNumber' => $account->account_number,
            'ifscCode' => $account->ifsc_code,
            'status' => $account->verification_status,
            'verifiedAt' => $account->verified_at?->toISOString(),
        ];
    }
}
