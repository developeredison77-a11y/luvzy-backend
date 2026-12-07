<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\MemberPageUpdated;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageAllowanceGrant;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSetting;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Legal\HostTermsService;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Safety\UserBlockService;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\MemberWalletService;
use App\Services\Wallet\RevenueShareCalculator;
use App\Support\ChatContactDetailsGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class ChatMessagingService
{
    /** A member counts as online when seen on the API within this many minutes. */
    private const ONLINE_WINDOW_MINUTES = 5;

    private ?HostCallPlanSetting $callPlanSetting = null;

    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly HostEarningsCreditService $hostEarnings,
        private readonly RevenueShareCalculator $revenue,
        private readonly EarningsHoldService $holds,
        private readonly HostTermsService $hostTerms,
        private readonly UserBlockService $blocks,
    ) {}

    public function conversations(User $viewer, string $search = '', int $perPage = 20): array
    {
        $this->markDelivered($viewer);
        $query = ChatConversation::query()
            ->where(fn ($pair) => $pair->where('boy_user_id', $viewer->id)->orWhere('girl_user_id', $viewer->id))
            ->whereHas('boy', fn ($user) => $user->where('status', 'active')->where('is_verified', true)->where('chat_enabled', true))
            ->whereHas('girl', fn ($user) => $user->where('status', 'active')->where('is_verified', true))
            ->whereHas('boy.profile', fn ($profile) => UserProfile::whereAgeAllowed($profile->where('account_type', 'boy')))
            ->whereHas('girl.profile', fn ($profile) => UserProfile::whereAgeAllowed($profile->where('account_type', 'girl')))
            ->whereNotExists(function ($blocked): void {
                $blocked->selectRaw('1')->from('user_interactions as chat_blocks')
                    ->where('chat_blocks.type', 'block')
                    ->where(fn ($pair) => $pair->where(fn ($outgoing) => $outgoing->whereColumn('chat_blocks.user_id', 'chat_conversations.boy_user_id')->whereColumn('chat_blocks.target_user_id', 'chat_conversations.girl_user_id'))
                        ->orWhere(fn ($incoming) => $incoming->whereColumn('chat_blocks.user_id', 'chat_conversations.girl_user_id')->whereColumn('chat_blocks.target_user_id', 'chat_conversations.boy_user_id')));
            })
            ->with([
                'boy.profile', 'girl.profile', 'boy.hostCallPlan', 'girl.hostCallPlan',
                'latestMessage', 'allowanceGrants',
            ])
            ->withCount(['messages as unread_count' => fn ($messages) => $messages->where('recipient_id', $viewer->id)->whereNull('read_at')])
            ->withMax(['messages as read_through_id' => fn ($messages) => $messages->where('sender_id', $viewer->id)->whereNotNull('read_at')], 'id')
            ->withMax(['messages as read_through_at' => fn ($messages) => $messages->where('sender_id', $viewer->id)->whereNotNull('read_at')], 'read_at')
            ->withMax(['messages as delivered_through_id' => fn ($messages) => $messages->where('sender_id', $viewer->id)->whereNotNull('delivered_at')], 'id');

        if (trim($search) !== '') {
            $query->where(function ($matching) use ($viewer, $search): void {
                $matching->whereHas('boy', fn ($user) => $user->where('id', '<>', $viewer->id)->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
                    ->orWhereHas('girl', fn ($user) => $user->where('id', '<>', $viewer->id)->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'));
            });
        }

        $page = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate(min(50, max(1, $perPage)));
        $funds = $this->viewerFunds($viewer);
        $otherIds = $page->getCollection()->map(fn (ChatConversation $conversation): int => (int) ($conversation->boy_user_id === $viewer->id ? $conversation->girl_user_id : $conversation->boy_user_id))->all();
        $chatBlocks = $this->chatBlockStates($viewer, $otherIds);
        $lockedHosts = $this->hostTerms->lockedAmong($otherIds);

        return [
            'data' => $page->getCollection()->map(fn (ChatConversation $conversation): array => $this->conversationPayload($conversation, $viewer, $funds, $chatBlocks, $lockedHosts))->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ];
    }

    public function unreadCount(User $viewer): int
    {
        // Every signed-in page checks this count, so it is also where messages reach the member's device.
        $this->markDelivered($viewer);

        return ChatMessage::query()
            ->where('recipient_id', $viewer->id)
            ->whereNull('read_at')
            ->count();
    }

    public function open(User $viewer, int $participantId): array
    {
        $participant = User::query()->with(['profile', 'hostCallPlan'])->findOrFail($participantId);
        [$boy, $girl] = $this->assertEligiblePair($viewer, $participant);

        try {
            $conversation = DB::transaction(function () use ($viewer, $participant, $boy, $girl): ChatConversation {
                $ids = [(int) $boy->id, (int) $girl->id];
                sort($ids, SORT_NUMERIC);
                User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                $existing = ChatConversation::query()
                    ->where('boy_user_id', $boy->id)
                    ->where('girl_user_id', $girl->id)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $existing;
                }

                $lockedGirl = User::query()->with(['profile', 'hostCallPlan'])->lockForUpdate()->findOrFail($girl->id);
                [$lockedBoy, $lockedGirl] = $this->assertEligiblePair($viewer->is($boy) ? User::query()->with('profile')->findOrFail($viewer->id) : User::query()->with('profile')->findOrFail($participant->id), $lockedGirl);
                $this->assertChatOn($viewer, $lockedGirl);
                if (! $lockedGirl->hostCallPlan || ! $lockedGirl->hostCallPlan->is_active) {
                    throw ValidationException::withMessages(['host_call_plan' => __('errors.chat.no_active_plan')]);
                }

                // No free messages: a boy's messages are paid from his coins as he sends them (see send()).
                return ChatConversation::query()->create(['boy_user_id' => $lockedBoy->id, 'girl_user_id' => $lockedGirl->id]);
            }, 3);
        } catch (QueryException $exception) {
            $conversation = ChatConversation::query()->where('boy_user_id', $boy->id)->where('girl_user_id', $girl->id)->first();
            if (! $conversation) {
                throw $exception;
            }
        }

        return $this->details($conversation, $viewer);
    }

    public function details(ChatConversation $conversation, User $viewer): array
    {
        $conversation = $this->authorizedConversation($conversation, $viewer);
        $this->markDelivered($viewer, (int) $conversation->id);
        $conversation->load(['boy.profile', 'girl.profile', 'boy.hostCallPlan', 'girl.hostCallPlan', 'allowanceGrants', 'latestMessage']);

        return $this->conversationPayload($conversation, $viewer);
    }

    public function messages(ChatConversation $conversation, User $viewer, ?int $afterId, ?int $beforeId, int $limit = 50): array
    {
        $conversation = $this->authorizedConversation($conversation, $viewer);
        $this->markDelivered($viewer, (int) $conversation->id);
        $query = $conversation->messages()->with(['sender.profile']);
        if ($afterId !== null) {
            $query->where('id', '>', $afterId)->orderBy('id');
        } elseif ($beforeId !== null) {
            $query->where('id', '<', $beforeId)->orderByDesc('id');
        } else {
            $query->orderByDesc('id');
        }

        $items = $query->limit(min(100, max(1, $limit)) + 1)->get();
        $hasMore = $items->count() > min(100, max(1, $limit));
        if ($hasMore) {
            $items = $items->take(min(100, max(1, $limit)));
        }
        if ($afterId === null) {
            $items = $items->sortBy('id')->values();
        }

        return [
            'data' => $items->map(fn (ChatMessage $message): array => $this->messagePayload($message, $viewer))->all(),
            'has_more' => $afterId === null && $hasMore,
            'next_before_id' => $afterId === null && $hasMore ? $items->first()?->id : null,
            'next_after_id' => $afterId !== null ? $items->last()?->id : null,
        ];
    }

    /** @param int|null $expectedPackageCoins the package price the sender saw; checked only when this send auto-charges */
    public function send(ChatConversation $conversation, User $sender, string $body, string $idempotencyKey, ?int $expectedPackageCoins = null): array
    {
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => __('errors.chat.message_required')]);
        }

        $charge = null;
        try {
            $message = DB::transaction(function () use ($conversation, $sender, $body, $idempotencyKey, $expectedPackageCoins, &$charge): ChatMessage {
                $charge = null;
                $lockedConversation = $this->lockConversationParticipants($conversation);
                $this->assertParticipant($lockedConversation, $sender);

                // A retry of a message that was already sent gets the original back, even if the other member has
                // since become unavailable (e.g. a host who must accept new Host Terms); only NEW messages are vetted.
                $existing = $lockedConversation->messages()->where('sender_id', $sender->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->body !== $body) {
                        throw new ConflictHttpException(__('errors.chat.retry_key_conflict'));
                    }

                    return $existing;
                }

                $this->authorizedConversation($lockedConversation, $sender);
                $recipient = User::query()->with(['profile', 'hostCallPlan'])->findOrFail($sender->is($lockedConversation->boy) ? $lockedConversation->girl_user_id : $lockedConversation->boy_user_id);
                [, $chatGirl] = $this->assertEligiblePair($sender, $recipient);
                $this->assertChatOn($sender, $chatGirl);
                $this->assertNoChatBlock($sender, (int) $recipient->id);

                if (ChatContactDetailsGuard::containsContactDetails($body)) {
                    throw ValidationException::withMessages(['body' => __('errors.chat.contact_details_blocked')]);
                }

                if ($this->role($sender) === 'boy' && $this->role($recipient) === 'girl') {
                    $grant = $lockedConversation->allowanceGrants()
                        ->whereColumn('messages_used', '<', 'messages_granted')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();
                    if (! $grant) {
                        // Pay-per-use: no message left, so one package of the host's current plan is charged now, in this
                        // same transaction. The key comes from the message, so a retry never reaches this point twice.
                        $grantKey = 'auto-'.substr(hash('sha256', $lockedConversation->id.':'.$sender->id.':'.$idempotencyKey), 0, 48);
                        $charge = $this->chargePackage($lockedConversation, $sender, $grantKey, $expectedPackageCoins, automatic: true);
                        $grant = $charge['grant'];
                    }
                    $grant->increment('messages_used');
                }

                $message = $lockedConversation->messages()->create([
                    'sender_id' => $sender->id,
                    'recipient_id' => $recipient->id,
                    'body' => $body,
                    'idempotency_key' => $idempotencyKey,
                ]);
                $lockedConversation->touch();

                return $message;
            }, 3);
        } catch (QueryException $exception) {
            $charge = null; // the transaction rolled back, so nothing was charged by this attempt
            $message = ChatMessage::query()->where('conversation_id', $conversation->id)->where('sender_id', $sender->id)->where('idempotency_key', $idempotencyKey)->first();
            if (! $message || $message->body !== $body) {
                throw $exception;
            }
        }

        if ($message->wasRecentlyCreated) {
            $this->notifyRecipient($message, $sender);
        }
        if ($charge !== null) {
            $this->broadcastCharge((int) $sender->id, (int) $message->recipient_id, $charge['hostEarned']);
        }

        return $this->messagePayload($message, $sender);
    }

    /**
     * "New message from X" in the recipient's inbox (Chats tab). One notification per conversation while it is unread,
     * so a burst of messages does not flood the inbox; a message after it has been read creates a new one.
     */
    private function notifyRecipient(ChatMessage $message, User $sender): void
    {
        try {
            // English is stored; the inbox renders the title in the recipient's language when it is read. The message
            // is the sender's own text, so its key is just the {excerpt} placeholder.
            app(MemberNotificationService::class)->notifyKey(
                (int) $message->recipient_id,
                $sender->name ? 'notifications.chat.new_message_title' : 'notifications.chat.new_message_title_anonymous',
                'notifications.chat.new_message_body',
                [...($sender->name ? ['name' => $sender->name] : []), 'excerpt' => Str::limit(preg_replace('/\s+/u', ' ', $message->body) ?? $message->body, 120)],
                'chat.message',
                ['conversation_id' => (int) $message->conversation_id, 'actor_id' => (int) $sender->id],
                'chat:'.$message->conversation_id,
                $sender,
                coalesceWhileUnread: true,
            );
        } catch (Throwable $exception) {
            // The message is saved; a notification problem must not turn sending into an error.
            report($exception);
        }
    }

    /** Blocks messages only (`chat`) or everything (`all`, the ordinary member block). */
    public function block(ChatConversation $conversation, User $viewer, string $scope): array
    {
        $conversation = $this->authorizedConversation($conversation, $viewer);
        $otherId = (int) ($conversation->boy_user_id === $viewer->id ? $conversation->girl_user_id : $conversation->boy_user_id);

        if ($scope === 'all') {
            $this->blocks->add((int) $viewer->id, $otherId, UserBlockService::FULL);

            return ['blocked' => 'all'];
        }

        $this->blocks->add((int) $viewer->id, $otherId, UserBlockService::CHAT);

        return $this->details($conversation, $viewer);
    }

    /** Removes only my own chat block. A full block is removed through DELETE /safety/blocked/{user}. */
    public function unblock(ChatConversation $conversation, User $viewer): array
    {
        $this->assertParticipant($conversation, $viewer);
        $otherId = (int) ($conversation->boy_user_id === $viewer->id ? $conversation->girl_user_id : $conversation->boy_user_id);
        $this->blocks->remove((int) $viewer->id, $otherId, UserBlockService::CHAT);

        $fullBlock = DB::table('user_interactions')->where('type', UserBlockService::FULL)->where(function ($query) use ($viewer, $otherId): void {
            $query->where(fn ($pair) => $pair->where('user_id', $viewer->id)->where('target_user_id', $otherId))
                ->orWhere(fn ($pair) => $pair->where('user_id', $otherId)->where('target_user_id', $viewer->id));
        })->exists();
        if ($fullBlock) {
            return ['blocked' => 'all'];
        }

        return $this->details($conversation, $viewer);
    }

    /** Refuses (403, neutral text per side) while a messages block exists in either direction. */
    private function assertNoChatBlock(User $viewer, int $otherId): void
    {
        $state = $this->chatBlockStates($viewer, [$otherId])[$otherId];
        if ($state['by_me']) {
            throw new AccessDeniedHttpException(__('errors.chat.you_blocked_messages'));
        }
        if ($state['by_them']) {
            throw new AccessDeniedHttpException(__('errors.chat.cannot_message'));
        }
    }

    /**
     * Online only on recent activity (and, for a host, her own availability switch); hidden for blocked or empty conversations.
     *
     * @param  list<int>|null  $lockedHosts  ids among the page's counterparts who must accept new Host Terms, when the caller already has them
     */
    private function presencePayload(ChatConversation $conversation, User $other, bool $blocked, ?array $lockedHosts = null): array
    {
        $hidden = ['online' => false, 'last_seen_at' => null];
        if ($blocked || $conversation->latestMessage === null) {
            return $hidden;
        }
        $seen = $other->last_seen_at;
        $online = $seen !== null && $seen->greaterThan(now()->subMinutes(self::ONLINE_WINDOW_MINUTES));
        if ($online && $this->role($other) === 'girl') {
            $online = $other->presence_status === 'online' && ! in_array((int) $other->id, $lockedHosts ?? $this->hostTerms->lockedAmong([(int) $other->id]), true);
        }

        return ['online' => $online, 'last_seen_at' => $seen?->toISOString()];
    }

    /**
     * Chat-block rows between the viewer and each counterpart, in one query.
     *
     * @param  list<int>  $otherIds
     * @return array<int, array{by_me: bool, by_them: bool}>
     */
    private function chatBlockStates(User $viewer, array $otherIds): array
    {
        $states = [];
        foreach ($otherIds as $id) {
            $states[$id] = ['by_me' => false, 'by_them' => false];
        }
        if ($otherIds === []) {
            return $states;
        }

        $rows = DB::table('user_interactions')->where('type', UserBlockService::CHAT)->where(function ($query) use ($viewer, $otherIds): void {
            $query->where(fn ($mine) => $mine->where('user_id', $viewer->id)->whereIn('target_user_id', $otherIds))
                ->orWhere(fn ($theirs) => $theirs->where('target_user_id', $viewer->id)->whereIn('user_id', $otherIds));
        })->get(['user_id', 'target_user_id']);
        foreach ($rows as $row) {
            if ((int) $row->user_id === (int) $viewer->id) {
                $states[(int) $row->target_user_id]['by_me'] = true;
            } else {
                $states[(int) $row->user_id]['by_them'] = true;
            }
        }

        return $states;
    }

    public function markRead(ChatConversation $conversation, User $viewer, ?int $throughId): int
    {
        $conversation = $this->authorizedConversation($conversation, $viewer);
        $query = $conversation->messages()->where('recipient_id', $viewer->id)->whereNull('read_at');
        if ($throughId !== null) {
            $query->where('id', '<=', $throughId);
        }

        // Read implies delivered (two blue ticks); the sender's open chat refreshes through the PATCH broadcast.
        $now = now();
        (clone $query)->whereNull('delivered_at')->update(['delivered_at' => $now]);

        return $query->update(['read_at' => $now]);
    }

    /**
     * Messages waiting for this member have now reached their device (two grey ticks): the member's website or
     * app has just fetched chat data. Each sender whose messages changed gets a realtime refresh so their ticks
     * update at once. Cheap when nothing is waiting (one indexed exists check).
     */
    public function markDelivered(User $viewer, ?int $conversationId = null): void
    {
        $waiting = ChatMessage::query()
            ->where('recipient_id', $viewer->id)
            ->whereNull('delivered_at')
            ->when($conversationId !== null, fn ($query) => $query->where('conversation_id', $conversationId));
        $senderIds = (clone $waiting)->distinct()->pluck('sender_id')->map(fn ($id): int => (int) $id)->all();
        if ($senderIds === []) {
            return;
        }

        $updated = $waiting->update(['delivered_at' => now()]);
        if ($updated === 0) {
            return;
        }
        foreach ($senderIds as $senderId) {
            try {
                event(new MemberPageUpdated($senderId, ['chat']));
            } catch (Throwable $exception) {
                // Delivery is saved; a realtime problem must not fail the recipient's request.
                report($exception);
            }
        }
    }

    public function purchaseExtension(ChatConversation $conversation, User $buyer, string $idempotencyKey, ?int $expectedCoins = null): array
    {
        $replayed = false;
        try {
            $grant = DB::transaction(function () use ($conversation, $buyer, $idempotencyKey, $expectedCoins, &$replayed): ChatMessageAllowanceGrant {
                $replayed = false;
                $lockedConversation = $this->lockConversationParticipants($conversation);
                $this->assertParticipant($lockedConversation, $buyer);
                abort_unless($buyer->is($lockedConversation->boy), 403);

                // A retry of a purchase that already completed returns the original result (no second debit), even if
                // the host has since become unavailable (e.g. must accept new Host Terms); only NEW purchases are vetted.
                $existing = $lockedConversation->allowanceGrants()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    $replayed = true;

                    return $existing;
                }

                $this->authorizedConversation($lockedConversation, $buyer);
                $this->assertNoChatBlock($buyer, (int) $lockedConversation->girl_user_id);
                $this->assertChatOn($buyer, User::query()->findOrFail($lockedConversation->girl_user_id));
                $remaining = (int) $lockedConversation->allowanceGrants()->selectRaw('COALESCE(SUM(messages_granted - messages_used), 0)')->value('COALESCE(SUM(messages_granted - messages_used), 0)');
                if ($remaining > 0) {
                    throw ValidationException::withMessages(['messages' => __('errors.chat.use_remaining_messages')]);
                }

                $grant = $this->chargePackage($lockedConversation, $buyer, $idempotencyKey, $expectedCoins, automatic: false)['grant'];

                return $grant;
            }, 3);
        } catch (QueryException $exception) {
            $grant = ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->where('idempotency_key', $idempotencyKey)->first();
            if (! $grant) {
                throw $exception;
            }
        }

        if ($replayed) {
            // The completed purchase is reported as it was; the host's current availability does not change that.
            $conversation->load(['boy.profile', 'girl.profile', 'boy.hostCallPlan', 'girl.hostCallPlan', 'allowanceGrants', 'latestMessage']);

            return $this->conversationPayload($conversation, $buyer);
        }

        return $this->details($conversation, $buyer);
    }

    /**
     * Charge the boy one message package of the host's current plan: lock girl, plan, wallet; check spending, wallet
     * and balance; create the 'extension' grant; debit the wallet; credit a paid host's share. Runs inside the caller's
     * transaction with the conversation already locked. $idempotencyKey is the grant's idempotency key; $automatic picks the
     * 409 (send) over the validation error (manual purchase) for an insufficient balance.
     *
     * @return array{grant: ChatMessageAllowanceGrant, hostEarned: bool}
     */
    private function chargePackage(ChatConversation $lockedConversation, User $buyer, string $idempotencyKey, ?int $expectedCoins, bool $automatic): array
    {
        $girl = User::query()->with(['profile', 'hostCallPlan'])->lockForUpdate()->findOrFail($lockedConversation->girl_user_id);
        $this->assertEligiblePair($buyer, $girl);
        $this->assertChatOn($buyer, $girl);
        $plan = HostCallPlan::query()->whereKey($girl->host_call_plan_id)->where('is_active', true)->lockForUpdate()->first();
        if (! $plan) {
            throw ValidationException::withMessages(['host_call_plan' => __('errors.chat.no_active_package')]);
        }

        $coins = $this->revenue->price($plan, RevenueShareCalculator::CHAT);
        if ($expectedCoins !== null && $expectedCoins !== $coins) {
            throw new ConflictHttpException(__('errors.chat.package_price_changed', ['coins' => $coins]));
        }
        $wallet = $this->wallets->coinWallet($buyer, lock: true);
        if ($this->holds->spendingPausedAfterUserLock($buyer)) {
            throw ValidationException::withMessages(['coins' => __('errors.wallet.spending_paused')]);
        }
        if (! $wallet->is_active) {
            throw ValidationException::withMessages(['wallet' => __('errors.wallet.unavailable')]);
        }
        if ($wallet->balance_units < $coins) {
            if ($automatic) {
                throw new ConflictHttpException(__('errors.chat.not_enough_coins_to_message', ['coins' => $coins, 'balance' => $wallet->balance_units]));
            }
            throw ValidationException::withMessages(['coins' => __('errors.chat.not_enough_coins', ['coins' => $coins, 'balance' => $wallet->balance_units])]);
        }

        $grant = $this->createAllowanceGrant($lockedConversation, $girl, $plan, 'extension', $idempotencyKey, $coins);
        $balanceBefore = (int) $wallet->balance_units;
        $balanceAfter = $balanceBefore - $coins;
        $wallet->forceFill(['balance_units' => $balanceAfter])->save();
        $ledgerKey = hash('sha256', 'chat-extension:'.$lockedConversation->id.':'.$idempotencyKey);
        $entry = WalletLedgerEntry::query()->create([
            'wallet_account_id' => $wallet->id,
            'direction' => 'debit',
            'units' => $coins,
            'balance_after' => $balanceAfter,
            'idempotency_key' => $ledgerKey,
            'reference_type' => 'chat_message_allowance',
            'reference_id' => (string) $grant->id,
            'reason' => 'Purchased additional chat messages.',
        ]);
        $grant->forceFill(['wallet_ledger_entry_id' => $entry->id])->save();

        // Paid hosts earn their plan share (30%) of the pack's revenue; the rest stays with the company.
        $hostEarned = false;
        if ($girl->is_paid_host) {
            $paise = $this->revenue->split($coins, (string) $plan->commission_percentage)->hostPaise;
            if ($paise > 0) {
                $this->hostEarnings->credit(
                    $girl,
                    $paise,
                    'chat-extension:'.$grant->id.':earning',
                    'chat_extension_earning',
                    (string) $grant->id,
                    'Earnings from a chat extension.',
                );
                $hostEarned = true;
            }
        }

        return ['grant' => $grant, 'hostEarned' => $hostEarned];
    }

    /**
     * Coins the viewer can spend on chat, read once so a conversation list does not repeat the queries per row.
     *
     * @return array{balance: int, paused: bool}
     */
    private function viewerFunds(User $viewer): array
    {
        if ($this->role($viewer) !== 'boy') {
            return ['balance' => 0, 'paused' => false];
        }

        return ['balance' => $this->walletBalance($viewer), 'paused' => $this->holds->spendingPaused($viewer)];
    }

    /** A package was charged while sending: refresh the boy's wallet and, when she earned, the host's earnings. */
    private function broadcastCharge(int $boyId, int $girlId, bool $hostEarned): void
    {
        $updates = [[$boyId, ['wallet']]];
        if ($hostEarned) {
            $updates[] = [$girlId, ['earnings']];
        }
        foreach ($updates as [$userId, $resources]) {
            try {
                event(new MemberPageUpdated($userId, $resources));
            } catch (Throwable $exception) {
                // The money is moved and the message saved; a realtime problem must not fail the request.
                report($exception);
            }
        }
    }

    /** @param array{balance: int, paused: bool}|null $funds the viewer's coins, when the caller already has them
     * @param array<int, array{by_me: bool, by_them: bool}>|null $chatBlocks chat-block state per counterpart id, when the caller already has it
     * @param list<int>|null $lockedHosts counterpart ids locked by pending Host Terms, when the caller already has them */
    private function conversationPayload(ChatConversation $conversation, User $viewer, ?array $funds = null, ?array $chatBlocks = null, ?array $lockedHosts = null): array
    {
        $boy = $conversation->boy;
        $girl = $conversation->girl;
        $other = $viewer->is($boy) ? $girl : $boy;
        $grants = $conversation->allowanceGrants ?? $conversation->allowanceGrants()->get();
        $grantRemaining = (int) $grants->sum(fn (ChatMessageAllowanceGrant $grant): int => $grant->remainingMessages());
        $isBoy = $this->role($viewer) === 'boy';
        $setting = $this->callPlanSetting();
        $currentPlan = $girl->hostCallPlan;
        $planIsActive = $currentPlan?->is_active === true;
        $funds ??= $this->viewerFunds($viewer);
        $walletBalance = $funds['balance'];
        // Pay-per-use: messages already granted come first, then as many packages as his coins cover at the host's price.
        $packageCoins = (int) $currentPlan?->chat_coins_per_package;
        $affordable = $isBoy && $planIsActive && $packageCoins > 0 && ! $funds['paused']
            ? intdiv($walletBalance, $packageCoins) * (int) $currentPlan->chat_message_limit
            : 0;
        $remaining = $grantRemaining + $affordable;
        $deliveredThroughId = array_key_exists('delivered_through_id', $conversation->getAttributes())
            ? $conversation->getAttribute('delivered_through_id')
            : $conversation->messages()->where('sender_id', $viewer->id)->whereNotNull('delivered_at')->max('id');
        $readThroughId = $conversation->getAttribute('read_through_id');
        $readThroughAt = $conversation->getAttribute('read_through_at');
        if (! array_key_exists('read_through_id', $conversation->getAttributes())) {
            $readMessage = $conversation->messages()->where('sender_id', $viewer->id)->whereNotNull('read_at')->orderByDesc('id')->first(['id', 'read_at']);
            $readThroughId = $readMessage?->id;
            $readThroughAt = $readMessage?->read_at?->toISOString();
        }
        $chatBlock = ($chatBlocks ?? $this->chatBlockStates($viewer, [(int) $other->id]))[(int) $other->id] ?? ['by_me' => false, 'by_them' => false];
        $blockedState = $chatBlock['by_me'] ? 'by_me' : ($chatBlock['by_them'] ? 'by_them' : null);
        $chatOff = $girl->chat_enabled ? null : ($viewer->is($girl) ? 'by_me' : 'by_them');
        $extension = $isBoy && $remaining === 0 && $planIsActive && $blockedState === null && $chatOff === null ? [
            'messages' => (int) $currentPlan->chat_message_limit,
            'coins' => (int) $currentPlan->chat_coins_per_package,
            'plan_name' => $currentPlan->name,
            'wallet_balance' => $walletBalance,
        ] : null;

        return [
            'id' => $conversation->id,
            'participant' => $this->participantPayload($other, $this->presencePayload($conversation, $other, $blockedState !== null, $lockedHosts)),
            'latest_message' => $conversation->latestMessage ? $this->messagePayload($conversation->latestMessage, $viewer) : null,
            'unread_count' => (int) ($conversation->unread_count ?? $conversation->messages()->where('recipient_id', $viewer->id)->whereNull('read_at')->count()),
            'updated_at' => $conversation->updated_at?->toISOString(),
            'read_through_id' => $readThroughId === null ? null : (int) $readThroughId,
            'read_through_at' => $readThroughAt === null ? null : (string) $readThroughAt,
            // My messages up to this id have reached the other member (two grey ticks).
            'delivered_through_id' => $deliveredThroughId === null ? null : (int) $deliveredThroughId,
            'messaging' => [
                'can_send' => $blockedState === null && $chatOff === null,
                'blocked' => $blockedState,
                // Girl switched chat off: past messages stay readable, nobody can send.
                'chat_off' => $chatOff,
                // Only my own side: whether I blocked messages from this member (a full block removes the conversation).
                'block_scope' => $chatBlock['by_me'] ? 'chat' : null,
                'unlimited' => ! $isBoy,
                'remaining' => $isBoy ? $remaining : null,
                'limit_reached' => $isBoy && $remaining === 0,
                'warning_threshold' => (int) ($setting?->chat_low_message_warning_threshold ?? 3),
                'extension' => $extension,
                // What one package costs now (the price send() charges), so a client can show it before the first send.
                'package' => $isBoy && $planIsActive && $chatOff === null ? [
                    'messages' => (int) $currentPlan->chat_message_limit,
                    'coins' => $this->revenue->price($currentPlan, RevenueShareCalculator::CHAT),
                ] : null,
                'wallet_balance' => $walletBalance,
            ],
        ];
    }

    /** The settings row is the same for every conversation of a request, so it is read once per service instance. */
    private function callPlanSetting(): ?HostCallPlanSetting
    {
        return $this->callPlanSetting ??= HostCallPlanSetting::query()->find(1);
    }

    /** @param array{online: bool, last_seen_at: ?string} $presence */
    private function participantPayload(User $user, array $presence): array
    {
        $profileKey = rtrim(strtr(base64_encode(Crypt::encryptString((string) $user->id)), '+/', '-_'), '=');
        $plan = $user->hostCallPlan;
        $paidRates = $user->is_paid_host && $plan?->is_active;

        return [
            'id' => $user->id,
            'handle' => $user->handle(),
            'name' => $user->name,
            'role' => $this->role($user),
            'online' => $presence['online'],
            'last_seen_at' => $presence['last_seen_at'],
            'age' => $user->displayAge(),
            'photo' => $user->profile_image_path ? route('api.website.home.profile-photo', ['user' => $user->id]) : null,
            'audio_call_enabled' => (bool) $user->audio_call_enabled,
            'video_call_enabled' => (bool) $user->video_call_enabled,
            'audio_coins_per_minute' => $paidRates ? (int) $plan->audio_coins_per_minute : 0,
            'video_coins_per_minute' => $paidRates ? (int) $plan->video_coins_per_minute : 0,
        ];
    }

    private function messagePayload(ChatMessage $message, User $viewer): array
    {
        return [
            'id' => $message->id,
            'sender_id' => $message->sender_id,
            'body' => $message->body,
            'mine' => $message->sender_id === $viewer->id,
            'read_at' => $message->read_at?->toISOString(),
            'delivered_at' => $message->delivered_at?->toISOString(),
            'created_at' => $message->created_at?->toISOString(),
        ];
    }

    private function createAllowanceGrant(ChatConversation $conversation, User $girl, HostCallPlan $plan, string $type, string $key, int $coins): ChatMessageAllowanceGrant
    {
        return $conversation->allowanceGrants()->create([
            'host_user_id' => $girl->id,
            'host_call_plan_id' => $plan->id,
            'grant_type' => $type,
            'plan_name_snapshot' => $plan->name,
            'plan_snapshot' => [
                'id' => $plan->id,
                'name' => $plan->name,
                'chat_message_limit' => (int) $plan->chat_message_limit,
                'chat_coins_per_package' => (int) $plan->chat_coins_per_package,
            ],
            'messages_granted' => (int) $plan->chat_message_limit,
            'messages_used' => 0,
            'coins_charged' => $coins,
            'idempotency_key' => $key,
        ]);
    }

    /** Lock both members before the conversation, so payment disputes and message charges share one lock order. */
    private function lockConversationParticipants(ChatConversation $conversation): ChatConversation
    {
        $ids = [(int) $conversation->boy_user_id, (int) $conversation->girl_user_id];
        sort($ids, SORT_NUMERIC);
        User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        $locked = ChatConversation::query()->lockForUpdate()->findOrFail($conversation->getKey());
        if ((int) $locked->boy_user_id !== (int) $conversation->boy_user_id
            || (int) $locked->girl_user_id !== (int) $conversation->girl_user_id) {
            throw new AccessDeniedHttpException(__('errors.chat.conversation_forbidden'));
        }

        return $locked;
    }

    private function assertParticipant(ChatConversation $conversation, User $viewer): void
    {
        if (! in_array($viewer->id, [$conversation->boy_user_id, $conversation->girl_user_id], true)) {
            throw new AccessDeniedHttpException(__('errors.chat.conversation_forbidden'));
        }
    }

    private function authorizedConversation(ChatConversation $conversation, User $viewer): ChatConversation
    {
        $this->assertParticipant($conversation, $viewer);

        $boy = User::query()->with('profile')->findOrFail($conversation->boy_user_id);
        $girl = User::query()->with('profile')->findOrFail($conversation->girl_user_id);
        $this->assertEligiblePair($viewer->is($boy) ? $boy : $girl, $viewer->is($boy) ? $girl : $boy);

        return $conversation;
    }

    /** @return array{0:User,1:User} */
    private function assertEligiblePair(User $viewer, User $target): array
    {
        $viewer->loadMissing('profile');
        $target->loadMissing('profile');
        $viewerRole = $this->role($viewer);
        $targetRole = $this->role($target);
        if ($viewer->is($target) || ! in_array($viewerRole, ['boy', 'girl'], true) || ! in_array($targetRole, ['boy', 'girl'], true) || $viewerRole === $targetRole) {
            throw new AccessDeniedHttpException(__('errors.chat.counterpart_only'));
        }
        if (! $viewer->canReadChat()) {
            throw new AccessDeniedHttpException(__('errors.chat.account_cannot_chat'));
        }
        $blocked = DB::table('user_interactions')->where('type', 'block')->where(function ($query) use ($viewer, $target): void {
            $query->where(fn ($pair) => $pair->where('user_id', $viewer->id)->where('target_user_id', $target->id))
                ->orWhere(fn ($pair) => $pair->where('user_id', $target->id)->where('target_user_id', $viewer->id));
        })->exists();
        if ($blocked) {
            throw new AccessDeniedHttpException(__('errors.chat.connection_unavailable'));
        }
        // One neutral answer for every "other member unavailable" case: no name, so ids cannot be walked to collect names.
        // A host who has not accepted the current Host Terms is locked out of the app: unavailable like any other member.
        if (! $target->canReadChat() || $this->hostTerms->requiresAcceptance($target)) {
            throw new AccessDeniedHttpException(__('errors.chat.member_unavailable'));
        }

        return $viewerRole === 'boy' ? [$viewer, $target] : [$target, $viewer];
    }

    /** Sending and buying chat messages need the girl's chat switched on; reading past chats does not. */
    private function assertChatOn(User $requester, User $girl): void
    {
        // Read the flag from the locked row, not the request's copy: she may have turned chat off since it was loaded.
        // Callers already hold this row's lock, so the locking read adds no contention and sees the latest commit.
        if ((bool) User::query()->whereKey($girl->getKey())->lockForUpdate()->value('chat_enabled')) {
            return;
        }
        throw new AccessDeniedHttpException($requester->is($girl) ? __('errors.chat.you_turned_chat_off') : __('errors.chat.chat_turned_off'));
    }

    private function role(User $user): ?string
    {
        return strtolower(trim((string) $user->profile?->account_type));
    }

    private function walletBalance(User $user): int
    {
        return (int) WalletAccount::query()
            ->where('user_id', $user->id)
            ->where('asset_type', 'coins')
            ->where('unit_code', 'COIN')
            ->where('is_active', true)
            ->value('balance_units');
    }
}
