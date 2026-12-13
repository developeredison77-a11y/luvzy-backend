<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\User;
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

    /** @return array<string, mixed> */
    public function details(User $user, ?AdminUser $admin): array
    {
        $can = fn (string $permission): bool => $admin?->hasPermission($permission) ?? false;
        $id = (int) $user->getKey();
        $isGirl = $user->profile?->account_type === 'girl';

        return [
            'account' => $this->account($user),
            'contactDetails' => $can('users.contact.view') ? $this->contact($user) : null,
            'profileDetails' => $can('users.profile.view') ? $this->profile($user) : null,
            'communication' => $this->communication($user, $isGirl),
            'activity' => $this->activity($id),
            'wallet' => $can('wallets.view') ? $this->wallet($id) : null,
            'payments' => $can('payments.view') ? $this->payments($id) : null,
            'withdrawals' => $can('withdrawals.review') && $isGirl ? $this->withdrawals($id) : null,
            'calls' => $can('calls.view') ? $this->calls($id, $isGirl) : null,
            'chats' => $can('conversations.view') ? $this->chats($id) : null,
            'stories' => $can('stories.view') ? $this->stories($id) : null,
            'reports' => $can('reports.review') ? $this->reports($id) : null,
            'spotlight' => $can('spotlight.view') ? $this->spotlight($id) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function account(User $user): array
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
            'isVerified' => (bool) $user->is_verified,
            // Girls only: whether she accepted the current Host Terms (versions and time; never IP or user agent).
            'hostTerms' => $this->hostTerms($user),
            'exploreVisible' => (bool) ($user->explore_visible ?? true),
            // Withdrawals pause while held (after a refunded or charged-back payment paid this host).
            'earningsHeldAt' => $user->earnings_held_at?->toISOString(),
            'earningsHoldReason' => $user->earnings_hold_reason,
            // Coin spending pauses while a chargeback on this member's purchase is open.
            'coinSpendingPausedAt' => $user->coin_spending_paused_at?->toISOString(),
            'coinSpendingPauseReason' => $user->coin_spending_pause_reason,
            // No profile row counts as on, the same rule MemberNotificationService uses.
            'notificationsEnabled' => $user->profile === null || (bool) $user->profile->notifications_enabled,
            'updatedAt' => $user->updated_at?->toISOString(),
            'lastActiveAt' => $lastActive?->toISOString(),
            'signInMethod' => $user->phone_number !== null ? 'Mobile number (OTP)' : ($user->email !== null ? 'Email and password' : 'Not set'),
        ];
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
            'planHistory' => $isGirl ? DB::table('host_call_plan_selections')
                ->where('host_user_id', $user->getKey())
                ->orderByDesc('selected_at')->orderByDesc('id')
                ->limit(self::RECENT)
                ->get(['plan_name', 'selected_at'])
                ->map(fn ($row): array => ['name' => $row->plan_name, 'selectedAt' => $this->iso($row->selected_at)])
                ->all() : [],
        ];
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
            'recent' => DB::table('wallet_ledger_entries as entry')
                ->join('wallet_accounts as wallet', 'wallet.id', '=', 'entry.wallet_account_id')
                ->where('wallet.user_id', $id)
                ->orderByDesc('entry.created_at')->orderByDesc('entry.id')
                ->limit(self::RECENT)
                ->get(['entry.id', 'wallet.asset_type', 'entry.direction', 'entry.units', 'entry.balance_after', 'entry.reference_type', 'entry.reason', 'entry.created_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'asset' => $row->asset_type,
                    'direction' => $row->direction,
                    'units' => (int) $row->units,
                    'balanceAfter' => (int) $row->balance_after,
                    'description' => $row->reason ?: $this->humanize((string) $row->reference_type),
                    'createdAt' => $this->iso($row->created_at),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function payments(int $id): array
    {
        $credited = DB::table('coin_purchases')->where('user_id', $id)->whereIn('status', CoinPurchase::CREDITED_STATUSES);

        return [
            'count' => DB::table('coin_purchases')->where('user_id', $id)->count(),
            'paidCount' => (clone $credited)->count(),
            'paidMinor' => (int) (clone $credited)->sum('amount_minor'),
            'refundedMinor' => (int) DB::table('coin_purchases')->where('user_id', $id)->sum('refunded_minor'),
            'coinsBought' => (int) (clone $credited)->sum('total_coins'),
            'recent' => DB::table('coin_purchases')->where('user_id', $id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::RECENT)
                ->get(['id', 'package_name', 'total_coins', 'amount_minor', 'currency', 'status', 'created_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'package' => $row->package_name,
                    'coins' => (int) $row->total_coins,
                    'amountMinor' => (int) $row->amount_minor,
                    'currency' => $row->currency,
                    'status' => $row->status,
                    'createdAt' => $this->iso($row->created_at),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function withdrawals(int $id): array
    {
        $account = DB::table('host_payout_accounts')->where('user_id', $id)->orderByDesc('id')->first(['bank_name', 'account_number_last4', 'verification_status']);

        return [
            'count' => DB::table('withdrawal_requests')->where('user_id', $id)->count(),
            'pendingCount' => DB::table('withdrawal_requests')->where('user_id', $id)->whereIn('status', HostWithdrawalService::RESERVED_STATUSES)->count(),
            'paidMinor' => (int) DB::table('withdrawal_requests')->where('user_id', $id)->whereNotNull('completed_at')->sum('amount_minor'),
            // Only the bank name and last four digits: full account numbers stay on the payout-details screen.
            'payoutAccount' => $account ? [
                'bankName' => $account->bank_name,
                'last4' => $account->account_number_last4,
                'verificationStatus' => $account->verification_status,
            ] : null,
            'recent' => DB::table('withdrawal_requests')->where('user_id', $id)
                ->orderByDesc('requested_at')->orderByDesc('id')->limit(self::RECENT)
                ->get(['id', 'request_reference', 'amount_minor', 'currency', 'status', 'requested_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'reference' => $row->request_reference,
                    'amountMinor' => (int) $row->amount_minor,
                    'currency' => $row->currency,
                    'status' => $row->status,
                    'requestedAt' => $this->iso($row->requested_at),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function calls(int $id, bool $isGirl = false): array
    {
        $involving = fn () => DB::table('call_sessions')->where(fn ($query) => $query->where('caller_id', $id)->orWhere('callee_id', $id));
        $recent = $involving()->orderByDesc('created_at')->orderByDesc('id')->limit(self::RECENT)
            ->get(['id', 'type', 'status', 'caller_id', 'callee_id', 'billed_minutes', 'created_at']);
        $names = DB::table('users')->whereIn('id', $recent->map(fn ($row): int => $this->otherParty($row, $id))->unique()->all())->pluck('name', 'id');

        return [
            'ratings' => $isGirl ? $this->ratings($id) : null,
            'count' => $involving()->count(),
            'answeredCount' => $involving()->whereNotNull('answered_at')->count(),
            'billedMinutes' => (int) $involving()->sum('billed_minutes'),
            'coinsSpent' => (int) DB::table('call_sessions')->where('caller_id', $id)->sum('coins_charged'),
            'earningsPaise' => (int) DB::table('call_sessions')->where('callee_id', $id)->sum('host_earnings_paise'),
            'recent' => $recent->map(fn ($row): array => [
                'id' => (int) $row->id,
                'type' => $row->type,
                'status' => $row->status,
                'direction' => (int) $row->caller_id === $id ? 'outgoing' : 'incoming',
                'otherUser' => $names->has($other = $this->otherParty($row, $id)) ? ['id' => $other, 'name' => $names->get($other) ?: 'Unnamed user'] : null,
                'billedMinutes' => (int) $row->billed_minutes,
                'active' => in_array($row->status, CallSession::ACTIVE_STATUSES, true),
                'createdAt' => $this->iso($row->created_at),
            ])->all(),
        ];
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
        $count = $rated()->count();
        $recent = $rated()->orderByDesc('id')->limit(self::RECENT)->get(['id', 'call_session_id', 'rater_user_id', 'stars', 'comment', 'created_at']);
        $names = DB::table('users')->whereIn('id', $recent->pluck('rater_user_id')->filter()->unique()->all())->pluck('name', 'id');

        return [
            'count' => $count,
            'average' => $count > 0 ? round((float) $rated()->avg('stars'), 2) : null,
            'skippedCount' => DB::table('call_ratings')->where('rated_user_id', $id)->where('skipped', true)->count(),
            'distribution' => collect([1, 2, 3, 4, 5])->mapWithKeys(fn (int $stars): array => [$stars => $rated()->where('stars', $stars)->count()])->all(),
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
            'recent' => DB::table('stories')->where('user_id', $id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::RECENT)
                ->get(['id', 'media_type', 'status', 'caption', 'hidden_at', 'deleted_at', 'created_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'mediaType' => $row->media_type,
                    'status' => $row->deleted_at ? 'deleted' : ($row->hidden_at ? 'hidden' : $row->status),
                    'caption' => $row->caption,
                    'createdAt' => $this->iso($row->created_at),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function reports(int $id): array
    {
        return [
            'against' => DB::table('user_reports')->where('reported_user_id', $id)->count(),
            'openAgainst' => DB::table('user_reports')->where('reported_user_id', $id)->whereIn('status', ['open', 'under_review'])->count(),
            'made' => DB::table('user_reports')->where('reporter_user_id', $id)->count(),
            'storyReportsMade' => DB::table('story_reports')->where('reporter_user_id', $id)->count(),
            'recent' => DB::table('user_reports')
                ->where(fn ($query) => $query->where('reported_user_id', $id)->orWhere('reporter_user_id', $id))
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::RECENT)
                ->get(['id', 'reported_user_id', 'category', 'status', 'priority', 'created_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'role' => (int) $row->reported_user_id === $id ? 'reported' : 'reporter',
                    'category' => $row->category,
                    'status' => $row->status,
                    'priority' => $row->priority,
                    'createdAt' => $this->iso($row->created_at),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function spotlight(int $id): array
    {
        return [
            'count' => DB::table('spotlight_bookings')->where('user_id', $id)->count(),
            'coinsSpent' => (int) DB::table('spotlight_bookings')->where('user_id', $id)->where('payment_status', 'paid')->sum('coins_charged'),
            'recent' => DB::table('spotlight_bookings')->where('user_id', $id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::RECENT)
                ->get(['id', 'reference', 'day_count', 'coins_charged', 'status', 'created_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'reference' => $row->reference,
                    'days' => (int) $row->day_count,
                    'coins' => (int) $row->coins_charged,
                    'status' => $row->status,
                    'createdAt' => $this->iso($row->created_at),
                ])->all(),
        ];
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
