<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AccountDeletion;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Calls\CalleeReachability;
use App\Services\HostWithdrawalService;
use App\Services\Legal\HostTermsService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything the admin user page shows about one member, section by section. A section is only built (and its data
 * only read) when the administrator has the permission that already guards the matching admin page, so this page
 * never shows more than the rest of the panel would. Message bodies, full bank details, OTP codes, passwords,
 * tokens, IP addresses and sign-up coordinates are never included.
 */
final class AdminUserDetailsService
{
    private const RECENT = 5;

    private const PRESENCE_STALE_MINUTES = 15;

    private const PRESENCE_HISTORY = 20;

    private const STATUS_HISTORY = 10;

    /** Rows added by one "Load more" click on any listing. */
    public const LOAD_MORE = 20;

    /**
     * One page of a listing (items in the same shape as the initial props) and whether more rows follow it.
     * Fetches one extra row to know; ordering is the same as the initial lists, with an id tiebreak, so pages continue it.
     *
     * @return array{data: list<array<string, mixed>>, hasMore: bool}
     */
    public function page(int $id, string $list, int $offset, int $limit): array
    {
        $rows = match ($list) {
            'status-history' => $this->statusHistoryRows($id, $offset, $limit + 1),
            'presence-history' => $this->presenceHistoryRows($id, $offset, $limit + 1),
            'plan-history' => $this->planHistoryRows($id, $offset, $limit + 1),
            'wallet' => $this->walletRows($id, $offset, $limit + 1),
            'payments' => $this->paymentRows($id, $offset, $limit + 1),
            'withdrawals' => $this->withdrawalRows($id, $offset, $limit + 1),
            'calls' => $this->callRows($id, $offset, $limit + 1),
            'stories' => $this->storyRows($id, $offset, $limit + 1),
            'reports' => $this->reportRows($id, $offset, $limit + 1),
            'spotlight' => $this->spotlightRows($id, $offset, $limit + 1),
            default => [],
        };

        return ['data' => array_slice($rows, 0, $limit), 'hasMore' => count($rows) > $limit];
    }

    /**
     * The newest status changes with the admin's name (a removed admin shows as "Administrator removed").
     *
     * @return array{data: list<array<string, mixed>>, hasMore: bool}
     */
    public function statusHistory(int $id): array
    {
        return $this->page($id, 'status-history', 0, self::STATUS_HISTORY);
    }

    /** @return list<array<string, mixed>> */
    private function statusHistoryRows(int $id, int $offset, int $limit): array
    {
        return DB::table('user_status_histories as history')
            ->leftJoin('admin_users as admin', 'admin.id', '=', 'history.admin_user_id')
            ->where('history.user_id', $id)
            ->orderByDesc('history.created_at')->orderByDesc('history.id')
            ->offset($offset)->limit($limit)
            ->get(['history.from_status', 'history.to_status', 'history.reason', 'history.created_at', 'admin.name as admin_name'])
            ->map(fn ($row): array => [
                'from' => $row->from_status,
                'to' => $row->to_status,
                'reason' => $row->reason,
                'actor' => $row->admin_name ?? 'Administrator removed',
                'createdAt' => $this->iso($row->created_at),
            ])->all();
    }

    /** @return array<string, mixed> */
    public function details(User $user, ?AdminUser $admin): array
    {
        $can = fn (string $permission): bool => $admin?->hasPermission($permission) ?? false;
        $id = (int) $user->getKey();
        $isGirl = $user->profile?->account_type === 'girl';
        $isBoy = $user->profile?->account_type === 'boy';

        return [
            'account' => $this->account($user, $isGirl),
            'contactDetails' => $can('users.contact.view') ? $this->contact($user) : null,
            'profileDetails' => $can('users.profile.view') ? $this->profile($user) : null,
            'communication' => $this->communication($user, $isGirl),
            'activity' => $this->activity($id),
            'wallet' => $can('wallets.view') ? $this->wallet($id) : null,
            // Coin purchases and Spotlight bookings only exist for boys; withdrawals only for girls. Nothing is read or sent for the other gender.
            'payments' => $can('payments.view') && $isBoy ? $this->payments($id) : null,
            'withdrawals' => $can('withdrawals.review') && $isGirl ? $this->withdrawals($id) : null,
            'calls' => $can('calls.view') ? $this->calls($id, $isGirl) : null,
            'chats' => $can('conversations.view') ? $this->chats($id) : null,
            'stories' => $can('stories.view') ? $this->stories($id) : null,
            'reports' => $can('reports.review') ? $this->reports($id) : null,
            'spotlight' => $can('spotlight.view') && $isBoy ? $this->spotlight($id) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function account(User $user, bool $isGirl): array
    {
        $lastSession = Schema::hasTable('sessions')
            ? DB::table('sessions')->where('user_id', $user->getKey())->max('last_activity')
            : null;
        $lastToken = DB::table('personal_access_tokens')
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->max('last_used_at');
        $lastActive = collect([
            $lastSession ? Carbon::createFromTimestamp((int) $lastSession) : null,
            $lastToken ? Carbon::parse($lastToken) : null,
        ])->filter()->max();

        return [
            // Listing position on the website (lower first; unique), set by moving rows or on the edit page.
            'orderNumber' => (int) $user->order_number,
            'presenceStatus' => $user->presence_status,
            'lastSeenAt' => $user->last_seen_at?->toISOString(),
            // A girl shown online whose app has not been used for a while may have closed it without switching offline.
            'presenceStale' => $isGirl && $user->presence_status === 'online'
                && ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subMinutes(self::PRESENCE_STALE_MINUTES))),
            ...$this->withHasMore('presenceHistory', $this->page((int) $user->getKey(), 'presence-history', 0, self::PRESENCE_HISTORY)),
            // Girls only: whether one of her phones can ring for an incoming call (reason: no_device, notifications_denied, call_alerts_blocked).
            'callReadiness' => $isGirl ? app(CalleeReachability::class)->ringReadiness($user) : null,
            'isVerified' => (bool) $user->is_verified,
            // Girls only: whether she accepted the current Host Terms (versions and time; never IP or user agent).
            'hostTerms' => $this->hostTerms($user),
            'exploreVisible' => (bool) ($user->explore_visible ?? true),
            // Withdrawals pause while held (after a refunded or charged-back payment paid this host).
            'earningsHeldAt' => $user->earnings_held_at?->toISOString(),
            'earningsHoldReason' => $user->earnings_hold_reason,
            // Chargebacks still open on the people who paid this host: shown in the release form and recorded in the audit on release.
            'earningsHoldDisputes' => $isGirl && $user->earnings_held_at !== null ? app(WithdrawalRiskPresenter::class)->openPayerDisputes((int) $user->getKey()) : [],
            // Coin spending pauses while a chargeback on this member's purchase is open.
            'coinSpendingPausedAt' => $user->coin_spending_paused_at?->toISOString(),
            'coinSpendingPauseReason' => $user->coin_spending_pause_reason,
            // No profile row counts as on, the same rule MemberNotificationService uses.
            'notificationsEnabled' => $user->profile === null || (bool) $user->profile->notifications_enabled,
            'updatedAt' => $user->updated_at?->toISOString(),
            'lastActiveAt' => $lastActive?->toISOString(),
            'signInMethod' => $user->isDeleted() ? 'Account deleted' : ($user->phone_number !== null ? 'Mobile number (OTP)' : ($user->email !== null ? 'Email and password' : 'Not set')),
            'deletion' => $user->isDeleted() ? $this->deletion((int) $user->getKey()) : null,
        ];
    }

    /** Erasure progress of a deleted account (no reason text: it is the member's own words). @return array<string, mixed>|null */
    private function deletion(int $userId): ?array
    {
        $deletion = AccountDeletion::query()->where('user_id', $userId)->first();

        return $deletion === null ? null : [
            'status' => $deletion->status,
            'source' => $deletion->source,
            'requestedAt' => $deletion->requested_at?->toISOString(),
            'erasedAt' => $deletion->erased_at?->toISOString(),
            'retainUntil' => $deletion->retain_until?->toISOString(),
            'violation' => $deletion->violation,
            'lastErrorCode' => $deletion->last_error_code,
        ];
    }

    /**
     * The last changes of `users.presence_status`, newest first, with the admin's name for admin changes (one query).
     *
     * @return list<array{from: string|null, to: string, source: string, admin: string|null, createdAt: string|null}>
     */
    private function presenceHistoryRows(int $id, int $offset, int $limit): array
    {
        return DB::table('member_presence_changes as pc')
            ->leftJoin('admin_users as admin', 'admin.id', '=', 'pc.admin_user_id')
            ->where('pc.user_id', $id)
            ->orderByDesc('pc.created_at')->orderByDesc('pc.id')
            ->offset($offset)->limit($limit)
            ->get(['pc.from_status', 'pc.to_status', 'pc.source', 'pc.created_at', 'admin.name as admin_name'])
            ->map(fn ($row): array => [
                'from' => $row->from_status,
                'to' => $row->to_status,
                'source' => $row->source,
                'admin' => $row->admin_name,
                'createdAt' => $this->iso($row->created_at),
            ])->all();
    }

    /** @return array{status: string, currentVersion: string, acceptedVersion: string|null, acceptedAt: string|null}|null */
    private function hostTerms(User $user): ?array
    {
        $status = app(HostTermsService::class)->status($user);

        return $status === null ? null : [
            'status' => $status['status'],
            'currentVersion' => $status['current_version'],
            'acceptedVersion' => $status['accepted_version'],
            'acceptedAt' => $status['accepted_at'],
        ];
    }

    /** @return array<string, mixed> */
    private function contact(User $user): array
    {
        return [
            'phoneNumber' => $user->phone_number,
            'phoneVerifiedAt' => $user->phone_verified_at?->toISOString(),
            'email' => $user->email,
            'emailVerifiedAt' => $user->email_verified_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    private function profile(User $user): array
    {
        $profile = $user->profile;

        return [
            'dateOfBirth' => $profile?->date_of_birth?->toDateString(),
            'age' => $profile?->date_of_birth?->age,
            'dateOfBirthConfirmedAt' => $profile?->date_of_birth_confirmed_at?->toISOString(),
            'dateOfBirthConfirmedBy' => $profile?->date_of_birth_confirmed_by,
            'dateOfBirthSource' => $profile?->date_of_birth_confirmation_source,
            'bio' => $profile?->bio,
            'interests' => array_values(array_filter((array) ($profile?->interests ?? []), 'is_string')),
            'notificationsEnabled' => (bool) ($profile?->notifications_enabled ?? true),
            'photo' => [
                'status' => $user->profile_image_moderation_status,
                'hasPendingPhoto' => $user->pending_profile_image_path !== null,
                'submittedAt' => $user->profile_image_submitted_at?->toISOString(),
                'reviewedAt' => $user->profile_image_reviewed_at?->toISOString(),
                'reason' => $user->profile_image_moderation_reason,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function communication(User $user, bool $isGirl): array
    {
        $plan = $isGirl ? $user->hostCallPlan : null;

        return [
            'videoCallEnabled' => (bool) $user->video_call_enabled,
            'audioCallEnabled' => (bool) $user->audio_call_enabled,
            'chatEnabled' => (bool) $user->chat_enabled,
            'isPaidHost' => (bool) $user->is_paid_host,
            'hostPlan' => $plan ? [
                'name' => $plan->name,
                'selectedAt' => $user->host_plan_selected_at?->toISOString(),
                'videoCoinsPerMinute' => (int) $plan->video_coins_per_minute,
                'audioCoinsPerMinute' => (int) $plan->audio_coins_per_minute,
                'chatMessageLimit' => (int) $plan->chat_message_limit,
                'chatCoinsPerPackage' => (int) $plan->chat_coins_per_package,
                'commissionPercentage' => (string) $plan->commission_percentage,
            ] : null,
            ...$this->withHasMore('planHistory', $isGirl ? $this->page((int) $user->getKey(), 'plan-history', 0, self::RECENT) : ['data' => [], 'hasMore' => false]),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function planHistoryRows(int $id, int $offset, int $limit): array
    {
        return DB::table('host_call_plan_selections')
            ->where('host_user_id', $id)
            ->orderByDesc('selected_at')->orderByDesc('id')
            ->offset($offset)->limit($limit)
            ->get(['plan_name', 'selected_at'])
            ->map(fn ($row): array => ['name' => $row->plan_name, 'selectedAt' => $this->iso($row->selected_at)])
            ->all();
    }

    /**
     * @param  array{data: list<array<string, mixed>>, hasMore: bool}  $page
     * @return array<string, mixed>
     */
    private function withHasMore(string $key, array $page): array
    {
        return [$key => $page['data'], $key.'HasMore' => $page['hasMore']];
    }

    /** @return array<string, int> */
    private function activity(int $id): array
    {
        $interaction = fn (string $column, string $type): int => DB::table('user_interactions')->where($column, $id)->where('type', $type)->count();

        return [
            'likesSent' => $interaction('user_id', 'like'),
            'likesReceived' => $interaction('target_user_id', 'like'),
            'interestsSent' => DB::table('interests')->where('user_id', $id)->count(),
            'interestsReceived' => DB::table('interests')->where('target_user_id', $id)->count(),
            'blockedByThem' => $interaction('user_id', 'block'),
            'blockedThem' => $interaction('target_user_id', 'block'),
            'storyViews' => DB::table('story_views')->where('user_id', $id)->count(),
            'storyComments' => DB::table('story_comments')->where('user_id', $id)->whereNull('deleted_at')->count(),
            'storyReactions' => DB::table('story_reactions')->where('user_id', $id)->count(),
            'notifications' => DB::table('user_notifications')->where('user_id', $id)->count(),
            'unreadNotifications' => DB::table('user_notifications')->where('user_id', $id)->whereNull('read_at')->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function wallet(int $id): array
    {
        $wallets = DB::table('wallet_accounts')->where('user_id', $id)->get(['id', 'asset_type', 'balance_units', 'is_active'])->keyBy('asset_type');
        $describe = fn (?object $wallet): ?array => $wallet ? ['id' => (int) $wallet->id, 'balance' => (int) $wallet->balance_units, 'isActive' => (bool) $wallet->is_active] : null;

        return [
            'coins' => $describe($wallets->get(MemberWalletService::COINS)),
            'earnings' => $describe($wallets->get(MemberWalletService::EARNINGS)),
            ...$this->withHasMore('recent', $this->page($id, 'wallet', 0, self::RECENT)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function walletRows(int $id, int $offset, int $limit): array
    {
        return DB::table('wallet_ledger_entries as entry')
            ->join('wallet_accounts as wallet', 'wallet.id', '=', 'entry.wallet_account_id')
            ->where('wallet.user_id', $id)
            ->orderByDesc('entry.created_at')->orderByDesc('entry.id')
            ->offset($offset)->limit($limit)
            ->get(['entry.id', 'wallet.asset_type', 'entry.direction', 'entry.units', 'entry.balance_after', 'entry.reference_type', 'entry.reason', 'entry.created_at'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'asset' => $row->asset_type,
                'direction' => $row->direction,
                'units' => (int) $row->units,
                'balanceAfter' => (int) $row->balance_after,
                'description' => $row->reason ?: $this->humanize((string) $row->reference_type),
                'createdAt' => $this->iso($row->created_at),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function payments(int $id): array
    {
        $statuses = CoinPurchase::CREDITED_STATUSES;
        $marks = implode(', ', array_fill(0, count($statuses), '?'));
        $totals = DB::table('coin_purchases')->where('user_id', $id)->selectRaw(
            "COUNT(*) as total, COUNT(CASE WHEN status IN ({$marks}) THEN 1 END) as paid_count, "
            ."SUM(CASE WHEN status IN ({$marks}) THEN amount_minor END) as paid_minor, SUM(refunded_minor) as refunded_minor, "
            ."SUM(CASE WHEN status IN ({$marks}) THEN total_coins END) as coins_bought",
            [...$statuses, ...$statuses, ...$statuses],
        )->first();

        return [
            'count' => (int) $totals->total,
            'paidCount' => (int) $totals->paid_count,
            'paidMinor' => (int) $totals->paid_minor,
            'refundedMinor' => (int) $totals->refunded_minor,
            'coinsBought' => (int) $totals->coins_bought,
            ...$this->withHasMore('recent', $this->page($id, 'payments', 0, self::RECENT)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function paymentRows(int $id, int $offset, int $limit): array
    {
        return DB::table('coin_purchases')->where('user_id', $id)
            ->orderByDesc('created_at')->orderByDesc('id')->offset($offset)->limit($limit)
            ->get(['id', 'package_name', 'total_coins', 'amount_minor', 'currency', 'status', 'created_at'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'package' => $row->package_name,
                'coins' => (int) $row->total_coins,
                'amountMinor' => (int) $row->amount_minor,
                'currency' => $row->currency,
                'status' => $row->status,
                'createdAt' => $this->iso($row->created_at),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function withdrawals(int $id): array
    {
        $totals = DB::table('withdrawal_requests')->where('user_id', $id)->selectRaw(
            'COUNT(*) as total, COUNT(CASE WHEN status IN ('.implode(', ', array_fill(0, count(HostWithdrawalService::RESERVED_STATUSES), '?')).') THEN 1 END) as pending_count, '
            .'SUM(CASE WHEN completed_at IS NOT NULL THEN COALESCE(net_payable_minor, amount_minor) END) as paid_minor',
            [...HostWithdrawalService::RESERVED_STATUSES],
        )->first();
        // Through the model: bank_name is stored encrypted.
        $account = HostPayoutAccount::query()->where('user_id', $id)->orderByDesc('id')->first(['id', 'bank_name', 'account_number_last4', 'verification_status']);

        return [
            'count' => (int) $totals->total,
            'pendingCount' => (int) $totals->pending_count,
            'paidMinor' => (int) $totals->paid_minor,
            // Only the bank name and last four digits: full account numbers stay on the payout-details screen.
            'payoutAccount' => $account ? [
                'bankName' => $account->bank_name,
                'last4' => $account->account_number_last4,
                'verificationStatus' => $account->verification_status,
            ] : null,
            ...$this->withHasMore('recent', $this->page($id, 'withdrawals', 0, self::RECENT)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function withdrawalRows(int $id, int $offset, int $limit): array
    {
        return DB::table('withdrawal_requests')->where('user_id', $id)
            ->orderByDesc('requested_at')->orderByDesc('id')->offset($offset)->limit($limit)
            ->get(['id', 'request_reference', 'amount_minor', 'currency', 'status', 'requested_at'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'reference' => $row->request_reference,
                'amountMinor' => (int) $row->amount_minor,
                'currency' => $row->currency,
                'status' => $row->status,
                'requestedAt' => $this->iso($row->requested_at),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function calls(int $id, bool $isGirl = false): array
    {
        $involving = fn () => DB::table('call_sessions')->where(fn ($query) => $query->where('caller_id', $id)->orWhere('callee_id', $id));
        $totals = $involving()->selectRaw(
            'COUNT(*) as total, COUNT(CASE WHEN answered_at IS NOT NULL THEN 1 END) as answered_count, SUM(billed_minutes) as billed_minutes, '
            .'SUM(CASE WHEN caller_id = ? THEN coins_charged END) as coins_spent, SUM(CASE WHEN callee_id = ? THEN host_earnings_paise END) as earnings_paise',
            [$id, $id],
        )->first();

        return [
            'ratings' => $isGirl ? $this->ratings($id) : null,
            'count' => (int) $totals->total,
            'answeredCount' => (int) $totals->answered_count,
            'billedMinutes' => (int) $totals->billed_minutes,
            'coinsSpent' => (int) $totals->coins_spent,
            'earningsPaise' => (int) $totals->earnings_paise,
            ...$this->withHasMore('recent', $this->page($id, 'calls', 0, self::RECENT)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function callRows(int $id, int $offset, int $limit): array
    {
        $recent = DB::table('call_sessions')->where(fn ($query) => $query->where('caller_id', $id)->orWhere('callee_id', $id))
            ->orderByDesc('created_at')->orderByDesc('id')->offset($offset)->limit($limit)
            ->get(['id', 'type', 'status', 'caller_id', 'callee_id', 'billed_minutes', 'created_at']);
        $names = DB::table('users')->whereIn('id', $recent->map(fn ($row): int => $this->otherParty($row, $id))->unique()->all())->pluck('name', 'id');

        return $recent->map(fn ($row): array => [
            'id' => (int) $row->id,
            'type' => $row->type,
            'status' => $row->status,
            'direction' => (int) $row->caller_id === $id ? 'outgoing' : 'incoming',
            'otherUser' => $names->has($other = $this->otherParty($row, $id)) ? ['id' => $other, 'name' => $names->get($other) ?: 'Unnamed user'] : null,
            'billedMinutes' => (int) $row->billed_minutes,
            'active' => in_array($row->status, CallSession::ACTIVE_STATUSES, true),
            'createdAt' => $this->iso($row->created_at),
        ])->all();
    }

    /**
     * What callers rated this host: average and count of star ratings (skips are counted apart, never averaged) and
     * the latest rated calls with the caller's comment. Shown with the calls section, so it needs calls.view.
     *
     * @return array<string, mixed>
     */
    private function ratings(int $id): array
    {
        $rated = fn () => DB::table('call_ratings')->where('rated_user_id', $id)->where('skipped', false)->whereNotNull('stars');
        $byStars = $rated()->selectRaw('stars, COUNT(*) as total')->groupBy('stars')->pluck('total', 'stars');
        $count = (int) $byStars->sum();
        $recent = $rated()->orderByDesc('id')->limit(self::RECENT)->get(['id', 'call_session_id', 'rater_user_id', 'stars', 'comment', 'created_at']);
        $names = DB::table('users')->whereIn('id', $recent->pluck('rater_user_id')->filter()->unique()->all())->pluck('name', 'id');

        return [
            'count' => $count,
            'average' => $count > 0 ? round((float) $rated()->avg('stars'), 2) : null,
            'skippedCount' => DB::table('call_ratings')->where('rated_user_id', $id)->where('skipped', true)->count(),
            'distribution' => collect([1, 2, 3, 4, 5])->mapWithKeys(fn (int $stars): array => [$stars => (int) ($byStars[$stars] ?? 0)])->all(),
            'recent' => $recent->map(fn ($row): array => [
                'id' => (int) $row->id,
                'callId' => (int) $row->call_session_id,
                'stars' => (int) $row->stars,
                'comment' => $row->comment,
                'rater' => $row->rater_user_id !== null && $names->has($row->rater_user_id) ? ['id' => (int) $row->rater_user_id, 'name' => $names->get($row->rater_user_id) ?: 'Unnamed user'] : null,
                'createdAt' => $this->iso($row->created_at),
            ])->all(),
        ];
    }

    /** Counts only: message text is never shown here. @return array<string, int> */
    private function chats(int $id): array
    {
        return [
            'conversations' => DB::table('chat_conversations')->where('boy_user_id', $id)->orWhere('girl_user_id', $id)->count(),
            'messagesSent' => DB::table('chat_messages')->where('sender_id', $id)->count(),
            'messagesReceived' => DB::table('chat_messages')->where('recipient_id', $id)->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function stories(int $id): array
    {
        return [
            'count' => DB::table('stories')->where('user_id', $id)->whereNull('deleted_at')->count(),
            'byStatus' => DB::table('stories')->where('user_id', $id)->whereNull('deleted_at')
                ->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status')
                ->map(fn ($total): int => (int) $total)->all(),
            ...$this->withHasMore('recent', $this->page($id, 'stories', 0, self::RECENT)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function storyRows(int $id, int $offset, int $limit): array
    {
        return DB::table('stories')->where('user_id', $id)
            ->orderByDesc('created_at')->orderByDesc('id')->offset($offset)->limit($limit)
            ->get(['id', 'media_type', 'status', 'caption', 'hidden_at', 'deleted_at', 'created_at'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'mediaType' => $row->media_type,
                'status' => $row->deleted_at ? 'deleted' : ($row->hidden_at ? 'hidden' : $row->status),
                'caption' => $row->caption,
                'createdAt' => $this->iso($row->created_at),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function reports(int $id): array
    {
        // Child safety reports never appear here, whoever looks; they live only in their restricted queue.
        $reports = fn () => UserReport::query()->where('is_sensitive', false);

        return [
            'against' => $reports()->where('reported_user_id', $id)->count(),
            'openAgainst' => $reports()->where('reported_user_id', $id)->whereIn('status', ['open', 'under_review'])->count(),
            'made' => $reports()->where('reporter_user_id', $id)->count(),
            'storyReportsMade' => DB::table('story_reports')->where('reporter_user_id', $id)->where('is_sensitive', false)->count(),
            ...$this->withHasMore('recent', $this->page($id, 'reports', 0, self::RECENT)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function reportRows(int $id, int $offset, int $limit): array
    {
        return UserReport::query()->where('is_sensitive', false)->toBase()
            ->where(fn ($query) => $query->where('reported_user_id', $id)->orWhere('reporter_user_id', $id))
            ->orderByDesc('created_at')->orderByDesc('id')->offset($offset)->limit($limit)
            ->get(['id', 'reported_user_id', 'category', 'status', 'priority', 'created_at'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'role' => (int) $row->reported_user_id === $id ? 'reported' : 'reporter',
                'category' => $row->category,
                'status' => $row->status,
                'priority' => $row->priority,
                'createdAt' => $this->iso($row->created_at),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function spotlight(int $id): array
    {
        return [
            'count' => DB::table('spotlight_bookings')->where('user_id', $id)->count(),
            'coinsSpent' => (int) DB::table('spotlight_bookings')->where('user_id', $id)->where('payment_status', 'paid')->sum('coins_charged'),
            ...$this->withHasMore('recent', $this->page($id, 'spotlight', 0, self::RECENT)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function spotlightRows(int $id, int $offset, int $limit): array
    {
        return DB::table('spotlight_bookings')->where('user_id', $id)
            ->orderByDesc('created_at')->orderByDesc('id')->offset($offset)->limit($limit)
            ->get(['id', 'reference', 'day_count', 'coins_charged', 'status', 'created_at'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'reference' => $row->reference,
                'days' => (int) $row->day_count,
                'coins' => (int) $row->coins_charged,
                'status' => $row->status,
                'createdAt' => $this->iso($row->created_at),
            ])->all();
    }

    private function otherParty(object $call, int $id): int
    {
        return (int) $call->caller_id === $id ? (int) $call->callee_id : (int) $call->caller_id;
    }

    private function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toISOString() : null;
    }

    private function humanize(string $value): string
    {
        $value = trim(str_replace(['_', '-', '.'], ' ', class_basename($value)));

        return $value === '' ? 'Wallet entry' : ucfirst(strtolower($value));
    }
}
