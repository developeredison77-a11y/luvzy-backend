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
use App\Models\UserNotification;
use App\Models\UserProfile;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Account\AccountErasureService;
use App\Services\Calls\CalleeReachability;
use App\Services\Legal\HostTermsService;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Safety\UserBlockService;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\MemberWalletService;
use App\Services\Wallet\RevenueShareCalculator;
use App\Support\MemberPhoto;
use App\Support\UgcTextGuard;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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
        private readonly CalleeReachability $reachability,
    ) {}

    /** @var array<int,true>|null callable (reachable) counterpart ids of the list being built, one query per list */
    private ?array $reachableIds = null;

    public function conversations(User $viewer, string $search = '', int $perPage = 20): array
    {
        $this->markDelivered($viewer);
        $query = ChatConversation::query()
            ->where(fn ($pair) => $pair->where('boy_user_id', $viewer->id)->orWhere('girl_user_id', $viewer->id))
            // Only chats with at least one message (either side): opening a chat without writing must not list it.
            ->whereHas('messages')
            // Both members available, or the other one deleted her account: that thread stays, read-only.
            ->where(function (Builder $pair) use ($viewer): void {
                $boy = fn (Builder $query) => $query
                    ->whereHas('boy', fn ($user) => $user->where('status', 'active')->where('is_verified', true)->where('chat_enabled', true))
                    ->whereHas('boy.profile', fn ($profile) => UserProfile::whereAgeAllowed($profile->where('account_type', 'boy')));
                $girl = fn (Builder $query) => $query
                    ->whereHas('girl', fn ($user) => $user->where('status', 'active')->where('is_verified', true))
                    ->whereHas('girl.profile', fn ($profile) => UserProfile::whereAgeAllowed($profile->where('account_type', 'girl')));
                $deleted = fn ($user) => $user->where('status', User::STATUS_DELETED);

                $pair->where(fn (Builder $both) => $both->where($boy)->where($girl))
                    ->orWhere(fn (Builder $mine) => $mine->where('boy_user_id', $viewer->id)->where($boy)->whereHas('girl', $deleted))
                    ->orWhere(fn (Builder $mine) => $mine->where('girl_user_id', $viewer->id)->where($girl)->whereHas('boy', $deleted));
            })
            ->whereNotExists(function ($blocked): void {
                $blocked->selectRaw('1')->from('user_interactions as chat_blocks')
                    ->where('chat_blocks.type', 'block')
                    ->where(fn ($pair) => $pair->where(fn ($outgoing) => $outgoing->whereColumn('chat_blocks.user_id', 'chat_conversations.boy_user_id')->whereColumn('chat_blocks.target_user_id', 'chat_conversations.girl_user_id'))
                        ->orWhere(fn ($incoming) => $incoming->whereColumn('chat_blocks.user_id', 'chat_conversations.girl_user_id')->whereColumn('chat_blocks.target_user_id', 'chat_conversations.boy_user_id')));
            })
            ->with([
                'boy.profile', 'girl.profile', 'boy.hostCallPlan', 'girl.hostCallPlan',
                'latestMessage',
                // Only grants with messages left matter to the payload (exhausted ones add 0 and are never the open pack).
                'allowanceGrants' => fn ($grants) => $grants->whereColumn('messages_used', '<', 'messages_granted'),
            ]);
        $this->withViewerAggregates($query, $viewer);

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
        $this->reachableIds = $this->reachability->reachableIds($page->getCollection()->map(fn (ChatConversation $conversation) => $conversation->boy_user_id === $viewer->id ? $conversation->girl : $conversation->boy)->filter()->all());
        try {
            $data = $page->getCollection()->map(fn (ChatConversation $conversation): array => $this->conversationPayload($conversation, $viewer, $funds, $chatBlocks, $lockedHosts))->all();
        } finally {
            $this->reachableIds = null;
        }

        return [
            'data' => $data,
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ];
    }

    /** Adds the viewer's unread / read-through / delivered-through figures as sub-selects, so no per-conversation query is needed. */
    private function withViewerAggregates(Builder $query, User $viewer): Builder
    {
        return $query
            ->withCount(['messages as unread_count' => fn ($messages) => $messages->where('recipient_id', $viewer->id)->whereNull('read_at')])
            ->withMax(['messages as read_through_id' => fn ($messages) => $messages->where('sender_id', $viewer->id)->whereNotNull('read_at')], 'id')
            ->withMax(['messages as read_through_at' => fn ($messages) => $messages->where('sender_id', $viewer->id)->whereNotNull('read_at')], 'read_at')
            ->withMax(['messages as delivered_through_id' => fn ($messages) => $messages->where('sender_id', $viewer->id)->whereNotNull('delivered_at')], 'id');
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

                // Pay on completion: messages 1..N-1 of a pack are free and never balance-blocked; the pack's price is debited when its last message is sent (see send()).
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
        $conversation = $this->authorizedConversation($conversation, $viewer, reading: true);
        $this->markDelivered($viewer, (int) $conversation->id);
        $conversation->loadMissing(['boy.profile', 'girl.profile', 'boy.hostCallPlan', 'girl.hostCallPlan', 'latestMessage']);
        $conversation->load('allowanceGrants');
        // One query for all four figures. The conversation list returns the raw max(read_at); this view always
        // returned an ISO string, so keep that.
        $figures = $this->withViewerAggregates(ChatConversation::query()->whereKey($conversation->getKey()), $viewer)->first();
        foreach (['unread_count', 'read_through_id', 'delivered_through_id'] as $attribute) {
            $conversation->setAttribute($attribute, $figures?->getAttribute($attribute));
        }
        $readAt = $figures?->getAttribute('read_through_at');
        $conversation->setAttribute('read_through_at', $readAt === null ? null : Carbon::parse($readAt)->toISOString());

        return $this->conversationPayload($conversation, $viewer);
    }

    public function messages(ChatConversation $conversation, User $viewer, ?int $afterId, ?int $beforeId, int $limit = 50): array
    {
        $conversation = $this->authorizedConversation($conversation, $viewer, reading: true);
        $this->markDelivered($viewer, (int) $conversation->id);
        $query = $conversation->messages();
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

    /** @param int|null $expectedPackageCoins the package price the sender saw; checked only when this send opens a new pack (which fixes its price) */
    public function send(ChatConversation $conversation, User $sender, string $body, string $idempotencyKey, ?int $expectedPackageCoins = null): array
    {
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => __('errors.chat.message_required')]);
        }

        $charge = null;
        $created = false;
        try {
            $message = DB::transaction(function () use ($conversation, $sender, $body, $idempotencyKey, $expectedPackageCoins, &$charge, &$created): ChatMessage {
                $charge = null;
                $created = false;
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

                $violation = UgcTextGuard::violation($body);
                if ($violation !== null) {
                    throw ValidationException::withMessages(['body' => __($violation === UgcTextGuard::CONTACT_DETAILS ? 'errors.chat.contact_details_blocked' : $violation)]);
                }

                if ($this->role($sender) === 'boy' && $this->role($recipient) === 'girl') {
                    // Prepaid grants (manual purchase, or sent before pay-on-completion) are used first, then the open pack.
                    $grant = $lockedConversation->allowanceGrants()
                        ->whereColumn('messages_used', '<', 'messages_granted')
                        ->orderByRaw('(paid_at is null and coins_charged = 0 and wallet_ledger_entry_id is null)')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();
                    if (! $grant) {
                        // Pay-on-completion: a new pack opens with no charge; its price is fixed now. The key comes from
                        // the message, so a retry never reaches this point twice.
                        $grantKey = 'auto-'.substr(hash('sha256', $lockedConversation->id.':'.$sender->id.':'.$idempotencyKey), 0, 48);
                        $grant = $this->openPack($lockedConversation, $sender, $grantKey, $expectedPackageCoins);
                    }
                    if ($grant->paid_at === null && ! $grant->isUnpaid()) {
                        // Already charged by the previous release while it was still live during deploy: record it as paid.
                        $grant->forceFill(['paid_at' => $grant->created_at ?? now(), 'price_coins' => max((int) $grant->price_coins, (int) $grant->coins_charged)])->save();
                    }
                    if ($grant->isUnpaid() && $grant->messages_used + 1 >= $grant->messages_granted) {
                        // This message completes the pack: its coins are debited now, in this same transaction. If the
                        // balance is short the whole send is rejected (nothing is created or debited).
                        $charge = $this->payPack($lockedConversation, $sender, $grant);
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
                $created = true;

                return $message;
            }, 3);
        } catch (QueryException $exception) {
            $charge = null; // the transaction rolled back, so nothing was charged by this attempt
            $created = false; // a replay of an already stored message never notifies again
            $message = ChatMessage::query()->where('conversation_id', $conversation->id)->where('sender_id', $sender->id)->where('idempotency_key', $idempotencyKey)->first();
            if (! $message || $message->body !== $body) {
                throw $exception;
            }
        }

        if ($charge !== null) {
            $this->broadcastCharge((int) $sender->id, (int) $message->recipient_id, $charge['hostEarned']);
        }

        if ($created) {
            // Only a freshly stored message notifies, once per unread burst. Never the message text: the row and the push are generic.
            app(AutomaticNotificationDispatcher::class)->send(
                AutomaticNotificationKeys::NEW_MESSAGE,
                (int) $message->recipient_id,
                [],
                ['conversation_id' => (int) $conversation->id, 'actor_id' => (int) $sender->id, 'link' => '/chats/'.$conversation->id],
                'chat:'.$conversation->id,
                $sender,
                true,
            );
        }

        return $this->messagePayload($message, $sender);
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
     * Online on recent activity for a boy, and on a host's own availability switch alone for a girl (CalleeReachability); hidden for blocked or empty conversations.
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
        if ($this->role($other) === 'girl') {
            // Same rule as calls and Explore: a host is online when she is switched online (not by recent activity).
            $reachable = $this->reachableIds ?? $this->reachability->reachableIds([$other]);
            $online = isset($reachable[(int) $other->id]) && ! in_array((int) $other->id, $lockedHosts ?? $this->hostTerms->lockedAmong([(int) $other->id]), true);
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
        $conversation = $this->authorizedConversation($conversation, $viewer, reading: true);
        $query = $conversation->messages()->where('recipient_id', $viewer->id)->whereNull('read_at');
        if ($throughId !== null) {
            $query->where('id', '<=', $throughId);
        }

        // Read implies delivered (two blue ticks); the sender's open chat refreshes through the PATCH broadcast.
        $now = now();
        (clone $query)->whereNull('delivered_at')->update(['delivered_at' => $now]);

        $count = $query->update(['read_at' => $now]);

        // The conversation is fully caught up, so its unread inbox notification is read too and the next burst notifies again.
        // Lock the conversation row first, as send() does, so a new message cannot slip between the check and the update.
        $cleared = DB::transaction(function () use ($conversation, $viewer, $now): int {
            $lockedConversation = ChatConversation::query()->lockForUpdate()->findOrFail($conversation->getKey());
            if ($lockedConversation->messages()->where('recipient_id', $viewer->id)->whereNull('read_at')->doesntExist()) {
                return UserNotification::query()
                    ->where('user_id', $viewer->id)
                    ->where('dedupe_key', 'chat:'.$conversation->id)
                    ->whereNull('read_at')
                    ->update(['read_at' => $now]);
            }

            return 0;
        }, 3);

        if ($cleared > 0) {
            try {
                event(new MemberPageUpdated((int) $viewer->id, ['notifications', 'home']));
            } catch (Throwable $exception) {
                // Read marking is saved; a realtime problem must not fail the request.
                report($exception);
            }
        }

        return $count;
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

                $grant = $this->chargePackage($lockedConversation, $buyer, $idempotencyKey, $expectedCoins)['grant'];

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
     * Manual prepaid purchase: charge the boy one message package of the host's current plan now: lock girl, plan,
     * wallet; check spending, wallet and balance; create the paid 'extension' grant; debit the wallet; credit a paid
     * host's share. Runs inside the caller's transaction with the conversation already locked.
     *
     * @return array{grant: ChatMessageAllowanceGrant, hostEarned: bool}
     */
    private function chargePackage(ChatConversation $lockedConversation, User $buyer, string $idempotencyKey, ?int $expectedCoins): array
    {
        $girl = User::query()->with(['profile', 'hostCallPlan'])->lockForUpdate()->findOrFail($lockedConversation->girl_user_id);
        $this->assertEligiblePair($buyer, $girl);
        $this->assertChatOn($buyer, $girl);
        $plan = $this->lockedActivePlan($girl);

        $coins = $this->revenue->price($plan, RevenueShareCalculator::CHAT);
        if ($expectedCoins !== null && $expectedCoins !== $coins) {
            throw new ConflictHttpException(__('errors.chat.package_price_changed', ['coins' => $coins]));
        }
        $wallet = $this->wallets->coinWallet($buyer, lock: true);
        $this->assertCanSpend($buyer, $wallet);
        if ($wallet->balance_units < $coins) {
            throw ValidationException::withMessages(['coins' => __('errors.chat.not_enough_coins', ['coins' => $coins, 'balance' => $wallet->balance_units])]);
        }

        $grant = $this->createAllowanceGrant($lockedConversation, $girl, $plan, 'extension', $idempotencyKey, $coins, $coins, now());
        $hostEarned = $this->debitPack($girl, $grant, $wallet, $coins, (string) $plan->commission_percentage, hash('sha256', 'chat-extension:'.$lockedConversation->id.':'.$idempotencyKey));

        return ['grant' => $grant, 'hostEarned' => $hostEarned];
    }

    /**
     * Opens an unpaid pack for the boy's first message of a new pack: nothing is charged and no balance is needed.
     * A member whose coin spending is paused (payment dispute or refund hold) cannot start a new pack.
     * The pack takes the host's current plan and price, so a later plan change does not alter it.
     */
    private function openPack(ChatConversation $lockedConversation, User $boy, string $grantKey, ?int $expectedCoins): ChatMessageAllowanceGrant
    {
        if ($this->holds->spendingPausedAfterUserLock($boy)) {
            throw ValidationException::withMessages(['coins' => __('errors.wallet.spending_paused')]);
        }
        $girl = User::query()->with(['profile', 'hostCallPlan'])->lockForUpdate()->findOrFail($lockedConversation->girl_user_id);
        $plan = $this->lockedActivePlan($girl);
        $coins = $this->revenue->price($plan, RevenueShareCalculator::CHAT);
        if ($expectedCoins !== null && $expectedCoins !== $coins) {
            throw new ConflictHttpException(__('errors.chat.package_price_changed', ['coins' => $coins]));
        }

        return $this->createAllowanceGrant($lockedConversation, $girl, $plan, 'extension', $grantKey, 0, $coins, null);
    }

    /**
     * Debits the open pack's snapshot price from the boy and credits the host, as the pack's last message is sent.
     * The ledger key comes from the grant, so the pack can only ever be paid once.
     *
     * @return array{grant: ChatMessageAllowanceGrant, hostEarned: bool}
     */
    private function payPack(ChatConversation $lockedConversation, User $boy, ChatMessageAllowanceGrant $grant): array
    {
        $coins = (int) $grant->price_coins;
        if ($coins <= 0) {
            // The plan price snapshot is free: the pack is complete, with nothing to debit or credit.
            $grant->forceFill(['paid_at' => now()])->save();

            return ['grant' => $grant, 'hostEarned' => false];
        }
        $girl = User::query()->with(['profile', 'hostCallPlan'])->lockForUpdate()->findOrFail($lockedConversation->girl_user_id);
        $wallet = $this->wallets->coinWallet($boy, lock: true);
        $this->assertCanSpend($boy, $wallet);
        if ($wallet->balance_units < $coins) {
            throw new ConflictHttpException(__('errors.chat.not_enough_coins_to_message', ['coins' => $coins, 'balance' => $wallet->balance_units]));
        }

        $commission = $grant->plan_snapshot['commission_percentage'] ?? $girl->hostCallPlan?->commission_percentage ?? '0';
        $grant->forceFill(['coins_charged' => $coins, 'paid_at' => now()])->save();
        $hostEarned = $this->debitPack($girl, $grant, $wallet, $coins, (string) $commission, hash('sha256', 'chat-pack:'.$grant->id.':payment'));

        return ['grant' => $grant, 'hostEarned' => $hostEarned];
    }

    private function lockedActivePlan(User $girl): HostCallPlan
    {
        $plan = HostCallPlan::query()->whereKey($girl->host_call_plan_id)->where('is_active', true)->lockForUpdate()->first();
        if (! $plan || (int) $plan->chat_message_limit < 1) {
            throw ValidationException::withMessages(['host_call_plan' => __('errors.chat.no_active_package')]);
        }

        return $plan;
    }

    private function assertCanSpend(User $buyer, WalletAccount $wallet): void
    {
        if ($this->holds->spendingPausedAfterUserLock($buyer)) {
            throw ValidationException::withMessages(['coins' => __('errors.wallet.spending_paused')]);
        }
        if (! $wallet->is_active) {
            throw ValidationException::withMessages(['wallet' => __('errors.wallet.unavailable')]);
        }
    }

    /** Wallet debit + ledger entry + paid host's share for one pack. Balance was already checked under the wallet lock. */
    private function debitPack(User $girl, ChatMessageAllowanceGrant $grant, WalletAccount $wallet, int $coins, string $commission, string $ledgerKey): bool
    {
        $balanceAfter = (int) $wallet->balance_units - $coins;
        $wallet->forceFill(['balance_units' => $balanceAfter])->save();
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
            // Coin value snapshotted when the pack opened; grants that predate the snapshot use the current value.
            $snapshotValue = $grant->plan_snapshot['coin_value_micro_inr'] ?? null;
            $paise = $this->revenue->split($coins, $commission, is_int($snapshotValue) && $snapshotValue > 0 ? $snapshotValue : null)->hostPaise;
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

        return $hostEarned;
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
        $isBoy = $this->role($viewer) === 'boy';
        $setting = $this->callPlanSetting();
        $currentPlan = $girl->hostCallPlan;
        $planIsActive = $currentPlan?->is_active === true;
        $funds ??= $this->viewerFunds($viewer);
        $walletBalance = $funds['balance'];
        // Pay-on-completion: a pack is charged when its last message is sent. Prepaid grants come first and need no coins.
        $prepaidRemaining = (int) $grants->filter(fn (ChatMessageAllowanceGrant $grant): bool => ! $grant->isUnpaid())->sum(fn (ChatMessageAllowanceGrant $grant): int => $grant->remainingMessages());
        $openPack = $grants->first(fn (ChatMessageAllowanceGrant $grant): bool => $grant->isUnpaid() && $grant->remainingMessages() > 0);
        $currentLimit = $planIsActive ? (int) $currentPlan->chat_message_limit : 0;
        $currentPrice = $planIsActive ? (int) $currentPlan->chat_coins_per_package : 0;
        $packLeft = $openPack ? $openPack->remainingMessages() : $currentLimit;
        $packPrice = $openPack ? (int) $openPack->price_coins : $currentPrice;
        $packRemaining = 0;
        $canPayNext = false;
        // A member with spending paused cannot open a new pack; finishing an already open pack stays possible up to its last message.
        $packStartBlocked = $isBoy && $funds['paused'] && $openPack === null && $prepaidRemaining === 0;
        if ($isBoy && $packLeft > 0 && ! $packStartBlocked) {
            $canPayNext = ! $funds['paused'] && $walletBalance >= $packPrice;
            // Affordable: the rest of this pack plus the full packs left coins cover. Otherwise all but the completing message.
            $packRemaining = $canPayNext
                ? $packLeft + ($currentPrice > 0 ? intdiv($walletBalance - $packPrice, $currentPrice) * $currentLimit : 0)
                : $packLeft - 1;
        }
        $remaining = $prepaidRemaining + $packRemaining;
        $hasNextCharge = $isBoy && $packLeft > 0;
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
        // The other member deleted her account: nothing can be sent, bought or called.
        $deleted = $other->isDeleted();
        if ($deleted) {
            $packLeft = 0;
            $remaining = 0;
            $hasNextCharge = false;
        }
        $chatBlock = ($chatBlocks ?? $this->chatBlockStates($viewer, [(int) $other->id]))[(int) $other->id] ?? ['by_me' => false, 'by_them' => false];
        $blockedState = $chatBlock['by_me'] ? 'by_me' : ($chatBlock['by_them'] ? 'by_them' : null);
        $chatOff = $deleted || $girl->chat_enabled ? null : ($viewer->is($girl) ? 'by_me' : 'by_them');
        $extension = ! $deleted && $isBoy && $remaining === 0 && $openPack === null && $planIsActive && $blockedState === null && $chatOff === null ? [
            'messages' => (int) $currentPlan->chat_message_limit,
            'coins' => (int) $currentPlan->chat_coins_per_package,
            'plan_name' => $currentPlan->name,
            'wallet_balance' => $walletBalance,
        ] : null;

        return [
            'id' => $conversation->id,
            'participant' => $deleted
                ? $this->deletedParticipantPayload($other)
                : $this->participantPayload($other, $this->presencePayload($conversation, $other, $blockedState !== null, $lockedHosts)),
            'latest_message' => $conversation->latestMessage ? $this->messagePayload($conversation->latestMessage, $viewer) : null,
            'unread_count' => (int) ($conversation->unread_count ?? $conversation->messages()->where('recipient_id', $viewer->id)->whereNull('read_at')->count()),
            'updated_at' => $conversation->updated_at?->toISOString(),
            'read_through_id' => $readThroughId === null ? null : (int) $readThroughId,
            'read_through_at' => $readThroughAt === null ? null : (string) $readThroughAt,
            // My messages up to this id have reached the other member (two grey ticks).
            'delivered_through_id' => $deliveredThroughId === null ? null : (int) $deliveredThroughId,
            'messaging' => [
                'can_send' => ! $deleted && $blockedState === null && $chatOff === null,
                'blocked' => $blockedState,
                // Girl switched chat off: past messages stay readable, nobody can send.
                'chat_off' => $chatOff,
                // Only my own side: whether I blocked messages from this member (a full block removes the conversation).
                'block_scope' => $chatBlock['by_me'] ? 'chat' : null,
                'unlimited' => ! $isBoy,
                'remaining' => $isBoy && ! $deleted ? $remaining : null,
                'limit_reached' => ! $deleted && $isBoy && $remaining === 0,
                'warning_threshold' => (int) ($setting?->chat_low_message_warning_threshold ?? 3),
                'extension' => $extension,
                // Pay-on-completion: messages he can send before the pack's last one, which is the one that is charged.
                'messages_until_charge' => $hasNextCharge ? $prepaidRemaining + ($packStartBlocked ? 0 : $packLeft - 1) : null,
                'next_charge_coins' => $hasNextCharge ? $packPrice : null,
                'can_afford_next_charge' => $hasNextCharge ? $canPayNext : null,
                // What one package costs now (the price send() charges), so a client can show it before the first send.
                'package' => ! $deleted && $isBoy && $planIsActive && $chatOff === null ? [
                    'messages' => (int) $currentPlan->chat_message_limit,
                    'coins' => $this->revenue->price($currentPlan, RevenueShareCalculator::CHAT),
                ] : null,
                'wallet_balance' => $walletBalance,
                // Coin spending is paused on his account (a payment dispute): adding coins will not unblock the pack's charge.
                'spending_paused' => $isBoy ? (bool) $funds['paused'] : null,
                // True while spending is paused and no pack is open: his next message would have to start a new pack, which is refused.
                'pack_start_blocked' => $isBoy ? $packStartBlocked : null,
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
            'deleted' => false,
            'handle' => $user->handle(),
            'name' => $user->name,
            'role' => $this->role($user),
            'online' => $presence['online'],
            'last_seen_at' => $presence['last_seen_at'],
            'age' => $user->displayAge(),
            'photo' => MemberPhoto::url($user),
            'audio_call_enabled' => (bool) $user->audio_call_enabled,
            'video_call_enabled' => (bool) $user->video_call_enabled,
            'audio_coins_per_minute' => $paidRates ? (int) $plan->audio_coins_per_minute : 0,
            'video_coins_per_minute' => $paidRates ? (int) $plan->video_coins_per_minute : 0,
        ];
    }

    private function deletedParticipantPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'deleted' => true,
            'handle' => null,
            'name' => AccountErasureService::DELETED_NAME,
            'role' => $this->role($user),
            'online' => false,
            'last_seen_at' => null,
            'age' => null,
            'photo' => null,
            'audio_call_enabled' => false,
            'video_call_enabled' => false,
            'audio_coins_per_minute' => 0,
            'video_coins_per_minute' => 0,
        ];
    }

    private function messagePayload(ChatMessage $message, User $viewer): array
    {
        return [
            'id' => $message->id,
            'sender_id' => $message->sender_id,
            'body' => $message->isRemoved() ? '' : $message->body,
            'removed' => $message->isRemoved(),
            'mine' => $message->sender_id === $viewer->id,
            'read_at' => $message->read_at?->toISOString(),
            'delivered_at' => $message->delivered_at?->toISOString(),
            'created_at' => $message->created_at?->toISOString(),
        ];
    }

    private function createAllowanceGrant(ChatConversation $conversation, User $girl, HostCallPlan $plan, string $type, string $key, int $coinsCharged, int $priceCoins, ?CarbonInterface $paidAt): ChatMessageAllowanceGrant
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
                'commission_percentage' => (string) $plan->commission_percentage,
                'coin_value_micro_inr' => $this->revenue->coinValueMicroInr(),
            ],
            'messages_granted' => (int) $plan->chat_message_limit,
            'messages_used' => 0,
            'coins_charged' => $coinsCharged,
            'price_coins' => $priceCoins,
            'paid_at' => $paidAt,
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

    /** @param  bool  $reading  a thread whose other member deleted her account can still be read, never written to */
    private function authorizedConversation(ChatConversation $conversation, User $viewer, bool $reading = false): ChatConversation
    {
        $this->assertParticipant($conversation, $viewer);

        $boy = User::query()->with('profile')->findOrFail($conversation->boy_user_id);
        $girl = User::query()->with('profile')->findOrFail($conversation->girl_user_id);
        $mine = $viewer->is($boy) ? $boy : $girl;
        $other = $viewer->is($boy) ? $girl : $boy;
        if ($reading && $other->isDeleted()) {
            if (! $mine->canReadChat()) {
                throw new AccessDeniedHttpException(__('errors.chat.account_cannot_chat'));
            }
        } else {
            $this->assertEligiblePair($mine, $other);
        }
        // Callers go on to read both members and their profiles; hand them over instead of loading them again.
        $conversation->setRelation('boy', $boy)->setRelation('girl', $girl);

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
