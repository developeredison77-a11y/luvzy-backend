<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\ChatConversation;
use App\Models\User;
use App\Models\UserReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Read model for admin Chat Monitoring. It only SELECTs: it never calls ChatMessagingService, never writes read_at,
 * delivered_at or conversation timestamps, and never dispatches events, notifications or jobs. Every chat_messages
 * query is scoped by conversation_id or by a primary-key id range, and message content is never cached.
 */
final class ChatMonitoringService
{
    private const PAGE_SIZE = 20;

    private const NAME_MATCH_CAP = 50;

    private const SEARCH_WINDOW = 2000;

    private const SEARCH_PAGE = 20;

    private const AROUND_HALF = 16;

    private const OPEN_REPORT_STATUSES = ['open', 'under_review'];

    private const OPERATIONS_TIMEZONE = 'Asia/Kolkata';

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: array<string, mixed>, nameMatchesCapped: bool}
     */
    public function list(AdminUser $admin, array $filters, bool $withPreviews, ?Cursor $cursor = null): array
    {
        $capped = false;
        $query = ChatConversation::query()
            ->select(['id', 'boy_user_id', 'girl_user_id', 'created_at', 'updated_at'])
            ->with(['boy:id,name,status,is_verified,profile_image_path', 'girl:id,name,status,is_verified,profile_image_path']);

        $this->applySearch($query, (string) ($filters['search'] ?? ''), $capped);
        $this->applyFilters($query, $filters);

        $direction = ($filters['sort'] ?? 'latest') === 'oldest' ? 'asc' : 'desc';
        $query->orderBy('updated_at', $direction)->orderBy('id', $direction);

        $paginator = $query->cursorPaginate(self::PAGE_SIZE, ['*'], 'cursor', $cursor)->withQueryString();
        $conversations = $paginator->getCollection();
        $hydration = $this->hydrate($conversations, $withPreviews);

        // Cursors are derived from the models, so read them before the models are turned into rows.
        return [
            'page' => [
                'data' => $conversations->map(fn (ChatConversation $conversation): array => $this->row($conversation, $admin, $hydration))->values()->all(),
                'path' => $paginator->path(),
                'per_page' => $paginator->perPage(),
                'next_cursor' => $paginator->nextCursor()?->encode(),
                'next_page_url' => $paginator->nextPageUrl(),
                'prev_cursor' => $paginator->previousCursor()?->encode(),
                'prev_page_url' => $paginator->previousPageUrl(),
            ],
            'nameMatchesCapped' => $capped,
        ];
    }

    /** @return array{totalConversations: int, messagesToday: int, activeConversationsToday: int, pendingReportedMessages: int, generatedAt: string} */
    public function stats(): array
    {
        $istDate = Carbon::now(self::OPERATIONS_TIMEZONE)->toDateString();

        return Cache::remember('admin:chat-monitoring:stats:v1:'.$istDate, 300, function (): array {
            $firstIdToday = $this->firstMessageIdSince(Carbon::now(self::OPERATIONS_TIMEZONE)->startOfDay());
            $today = $firstIdToday === null
                ? null
                : DB::table('chat_messages')->where('id', '>=', $firstIdToday)->selectRaw('COUNT(*) as messages, COUNT(DISTINCT conversation_id) as conversations')->first();

            return [
                'totalConversations' => (int) DB::table('chat_conversations')->count(),
                'messagesToday' => (int) ($today->messages ?? 0),
                'activeConversationsToday' => (int) ($today->conversations ?? 0),
                'pendingReportedMessages' => (int) DB::table('user_report_messages as urm')
                    ->join('user_reports as ur', 'ur.id', '=', 'urm.user_report_id')
                    ->where('ur.is_sensitive', false)
                    ->whereIn('ur.status', self::OPEN_REPORT_STATUSES)
                    ->count(),
                'generatedAt' => now()->toISOString(),
            ];
        });
    }

    /**
     * Report and block identity is gated: report lists and block direction need reports.review, reporter/reported ids need
     * reports.identities.view, and report snapshots need $withContent (evidence permission plus a recent step-up).
     *
     * @return array<string, mixed>
     */
    public function detail(ChatConversation $conversation, AdminUser $admin, bool $withContent): array
    {
        $conversation->load(['boy:id,name,status,is_verified,profile_image_path', 'girl:id,name,status,is_verified,profile_image_path']);
        $boy = (int) $conversation->boy_user_id;
        $girl = (int) $conversation->girl_user_id;
        $canReview = $admin->hasPermission('reports.review');
        $canIdentities = $admin->hasPermission('reports.identities.view');

        $messageCount = (int) DB::table('chat_messages')->where('conversation_id', $conversation->id)->count();
        $blocks = $this->pairBlocks($boy, $girl);
        $status = $this->statusOf($messageCount > 0, $blocks);

        // Child safety reports never appear here; they live only in their restricted queue.
        $reportedQuery = static fn (): QueryBuilder => DB::table('user_report_messages as urm')
            ->join('user_reports as ur', 'ur.id', '=', 'urm.user_report_id')
            ->where('ur.is_sensitive', false)
            ->where('urm.conversation_id', $conversation->id);
        $betweenQuery = static fn (): QueryBuilder => DB::table('user_reports')
            ->where('is_sensitive', false)
            ->where(static function (QueryBuilder $nested) use ($boy, $girl): void {
                $nested->where(static fn (QueryBuilder $pair) => $pair->where('reporter_user_id', $boy)->where('reported_user_id', $girl))
                    ->orWhere(static fn (QueryBuilder $pair) => $pair->where('reporter_user_id', $girl)->where('reported_user_id', $boy));
            });

        $reported = [];
        $between = [];
        if ($canReview) {
            $reported = $reportedQuery()
                ->orderByDesc('urm.id')
                ->limit(50)
                ->get(['urm.user_report_id', 'urm.chat_message_id', 'urm.sender_id', 'urm.body_snapshot', 'urm.sent_at', 'ur.status', 'ur.category'])
                ->map(static fn (object $row): array => [
                    'reportId' => (int) $row->user_report_id,
                    'reportStatus' => $row->status,
                    'category' => $row->category,
                    'chatMessageId' => $row->chat_message_id === null ? null : (int) $row->chat_message_id,
                    'senderId' => (int) $row->sender_id,
                    'sentAt' => $row->sent_at === null ? null : Carbon::parse($row->sent_at)->toISOString(),
                    'snapshot' => $withContent ? $row->body_snapshot : null,
                    'originalAvailable' => $row->chat_message_id !== null,
                ])->values()->all();

            $between = $betweenQuery()
                ->orderByDesc('id')
                ->limit(20)
                ->get(['id', 'category', 'status', 'created_at', 'reporter_user_id', 'reported_user_id'])
                ->map(static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'category' => $row->category,
                    'status' => $row->status,
                    'createdAt' => Carbon::parse($row->created_at)->toISOString(),
                    'reporterId' => $canIdentities && $row->reporter_user_id !== null ? (int) $row->reporter_user_id : null,
                    'reportedId' => $canIdentities && $row->reported_user_id !== null ? (int) $row->reported_user_id : null,
                ])->values()->all();
        }

        return [
            'conversation' => [
                'id' => (int) $conversation->id,
                'createdAt' => $conversation->created_at?->toISOString(),
                'lastActivityAt' => $conversation->updated_at?->toISOString(),
                'messageCount' => $messageCount,
                'status' => $status,
            ],
            'participants' => [
                'boy' => $this->participant($conversation->boy, $boy, $admin),
                'girl' => $this->participant($conversation->girl, $girl, $admin),
            ],
            'moderation' => [
                'restricted' => ! $canReview,
                'reportSummary' => [
                    'reportedMessages' => (int) $reportedQuery()->count(),
                    'reportsBetween' => (int) $betweenQuery()->count(),
                ],
                'reportedMessages' => $reported,
                'reportsBetween' => $between,
                'blocks' => array_map(static fn (object $block): array => ($canReview ? ['blockerId' => (int) $block->user_id, 'blockedId' => (int) $block->target_user_id] : []) + [
                    'scope' => $block->type === 'block' ? 'all' : 'chat',
                    'since' => $block->created_at === null ? null : Carbon::parse($block->created_at)->toISOString(),
                ], $blocks),
            ],
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, hasOlder: bool, hasNewer: bool}
     */
    public function messages(ChatConversation $conversation, AdminUser $admin, ?int $before, ?int $after, ?int $around, int $limit = 30, bool $withReportFlags = false): array
    {
        $limit = max(10, min(50, $limit));
        $base = fn (): QueryBuilder => DB::table('chat_messages')
            ->where('conversation_id', $conversation->id)
            ->select(['id', 'sender_id', 'body', 'created_at', 'delivered_at', 'read_at', 'removed_at']);

        if ($around !== null) {
            abort_unless(DB::table('chat_messages')->where('conversation_id', $conversation->id)->where('id', $around)->exists(), 404);
            $older = $base()->where('id', '<=', $around)->orderByDesc('id')->limit(self::AROUND_HALF + 1)->get();
            $newer = $base()->where('id', '>', $around)->orderBy('id')->limit(self::AROUND_HALF + 1)->get();
            $hasOlder = $older->count() > self::AROUND_HALF;
            $hasNewer = $newer->count() > self::AROUND_HALF;
            $rows = $older->take(self::AROUND_HALF)->reverse()->concat($newer->take(self::AROUND_HALF))->values();
        } elseif ($after !== null) {
            $fetched = $base()->where('id', '>', $after)->orderBy('id')->limit($limit + 1)->get();
            $hasOlder = true;
            $hasNewer = $fetched->count() > $limit;
            $rows = $fetched->take($limit)->values();
        } else {
            $fetched = $base()->when($before !== null, static fn ($query) => $query->where('id', '<', $before))->orderByDesc('id')->limit($limit + 1)->get();
            $hasOlder = $fetched->count() > $limit;
            $hasNewer = $before !== null;
            $rows = $fetched->take($limit)->reverse()->values();
        }

        // In a two-person chat a "reported" flag reveals who reported whom, so it needs reports.review like the moderation panel.
        $reported = $rows->isEmpty() || ! $withReportFlags
            ? []
            : DB::table('user_report_messages as urm')->join('user_reports as ur', 'ur.id', '=', 'urm.user_report_id')
                ->where('ur.is_sensitive', false)->whereIn('urm.chat_message_id', $rows->pluck('id'))->pluck('urm.chat_message_id')->flip()->all();
        $boy = (int) $conversation->boy_user_id;

        return [
            'data' => $rows->map(fn (object $row): array => $this->messageRow($row, $boy, $admin) + ['reported' => isset($reported[$row->id])])->all(),
            'hasOlder' => $hasOlder,
            'hasNewer' => $hasNewer,
        ];
    }

    /**
     * Searches at most SEARCH_WINDOW newest messages (below beforeId) of one conversation per call, so one request never
     * scans more than that many rows however long the history is.
     *
     * @return array{data: list<array<string, mixed>>, nextBeforeId: int|null, exhausted: bool, searchedBackTo: string|null}
     */
    public function search(ChatConversation $conversation, AdminUser $admin, string $term, ?int $sender, ?string $from, ?string $to, ?int $beforeId): array
    {
        $scoped = fn (): QueryBuilder => DB::table('chat_messages')
            ->where('conversation_id', $conversation->id)
            ->when($beforeId !== null, static fn ($query) => $query->where('id', '<', $beforeId));

        $floor = $scoped()->orderByDesc('id')->offset(self::SEARCH_WINDOW - 1)->limit(1)->first(['id']);
        $fromAt = $from === null ? null : Carbon::parse($from, self::OPERATIONS_TIMEZONE)->startOfDay()->setTimezone((string) config('app.timezone'));
        $toAt = $to === null ? null : Carbon::parse($to, self::OPERATIONS_TIMEZONE)->endOfDay()->setTimezone((string) config('app.timezone'));

        $rows = $scoped()
            ->when($floor !== null, static fn ($query) => $query->where('id', '>=', $floor->id))
            ->whereRaw("body LIKE ? ESCAPE '!'", [LikeSearch::pattern($term)])
            // Text kept as child safety evidence must not be findable by other admins.
            ->when(! $this->canReadRetained($admin), static fn ($query) => $query->whereNull('removed_at'))
            ->when($sender !== null, static fn ($query) => $query->where('sender_id', $sender))
            ->when($fromAt !== null, static fn ($query) => $query->where('created_at', '>=', $fromAt))
            ->when($toAt !== null, static fn ($query) => $query->where('created_at', '<=', $toAt))
            ->orderByDesc('id')
            ->limit(self::SEARCH_PAGE + 1)
            ->get(['id', 'sender_id', 'body', 'created_at']);

        $boy = (int) $conversation->boy_user_id;
        $more = $rows->count() > self::SEARCH_PAGE;
        $page = $rows->take(self::SEARCH_PAGE);
        $lastShown = $page->last();

        if ($more) {
            $nextBeforeId = (int) $lastShown->id;
            $searchedBackTo = $lastShown->created_at;
        } elseif ($floor !== null) {
            $nextBeforeId = (int) $floor->id;
            $searchedBackTo = DB::table('chat_messages')->where('id', $floor->id)->value('created_at');
        } else {
            $nextBeforeId = null;
            $searchedBackTo = null;
        }

        return [
            'data' => $page->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'senderId' => (int) $row->sender_id,
                'side' => (int) $row->sender_id === $boy ? 'boy' : 'girl',
                'body' => $row->body,
                'createdAt' => Carbon::parse($row->created_at)->toISOString(),
            ])->values()->all(),
            'nextBeforeId' => $nextBeforeId,
            'exhausted' => $nextBeforeId === null,
            'searchedBackTo' => $searchedBackTo === null ? null : Carbon::parse($searchedBackTo)->toISOString(),
        ];
    }

    /** @param  Builder<ChatConversation>  $query */
    private function applySearch(Builder $query, string $search, bool &$capped): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }
        if (ctype_digit($search) && strlen($search) <= 18) {
            $id = (int) $search;
            $query->where(static fn (Builder $nested) => $nested->where('chat_conversations.id', $id)
                ->orWhere('chat_conversations.boy_user_id', $id)
                ->orWhere('chat_conversations.girl_user_id', $id));

            return;
        }

        $ids = User::query()->whereRaw("name LIKE ? ESCAPE '!'", [LikeSearch::pattern($search)])->orderBy('id')->limit(self::NAME_MATCH_CAP)->pluck('id');
        $capped = $ids->count() >= self::NAME_MATCH_CAP;
        if ($ids->isEmpty()) {
            $query->whereRaw('1 = 0');

            return;
        }
        $query->where(static fn (Builder $nested) => $nested->whereIn('chat_conversations.boy_user_id', $ids)->orWhereIn('chat_conversations.girl_user_id', $ids));
    }

    /**
     * @param  Builder<ChatConversation>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['reported'])) {
            $query->whereIn('chat_conversations.id', static fn (QueryBuilder $sub) => $sub->select('urm.conversation_id')->from('user_report_messages as urm')
                ->join('user_reports as ur', 'ur.id', '=', 'urm.user_report_id')->where('ur.is_sensitive', false));
        }
        if (! empty($filters['from'])) {
            $query->where('chat_conversations.updated_at', '>=', Carbon::parse((string) $filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('chat_conversations.updated_at', '<=', Carbon::parse((string) $filters['to'])->endOfDay());
        }

        $hasMessages = static fn (QueryBuilder $sub) => $sub->selectRaw('1')->from('chat_messages')->whereColumn('chat_messages.conversation_id', 'chat_conversations.id');
        match ($filters['status'] ?? null) {
            'blocked' => $this->whereBlocked($query, ['block', 'chat_block']),
            'blocked_all' => $this->whereBlocked($query, ['block']),
            'blocked_chat' => $this->whereNotBlocked($this->whereBlocked($query, ['chat_block']), ['block']),
            'empty' => $this->whereNotBlocked($query->whereNotExists($hasMessages), ['block', 'chat_block']),
            'active' => $this->whereNotBlocked($query->whereExists($hasMessages), ['block', 'chat_block']),
            default => null,
        };
        if (($filters['sort'] ?? null) === 'last_message') {
            $query->whereExists($hasMessages);
        }
    }

    /**
     * Conversations whose pair has one of $types in either direction: two single-direction EXISTS, each an exact lookup on the
     * (user_id, target_user_id, type) unique index (one OR-ed subquery would fall back to a full scan per row).
     *
     * @param  Builder<ChatConversation>  $query
     * @param  list<string>  $types
     */
    private function whereBlocked(Builder $query, array $types): Builder
    {
        return $query->where(fn (Builder $nested) => $nested
            ->whereExists($this->blockDirection($types, 'boy_user_id', 'girl_user_id'))
            ->orWhereExists($this->blockDirection($types, 'girl_user_id', 'boy_user_id')));
    }

    /**
     * No block of $types in either direction. Two single-direction NOT EXISTS, each an exact lookup on the
     * (user_id, target_user_id, type) unique index.
     *
     * @param  Builder<ChatConversation>  $query
     * @param  list<string>  $types
     */
    private function whereNotBlocked(Builder $query, array $types): Builder
    {
        return $query
            ->whereNotExists($this->blockDirection($types, 'boy_user_id', 'girl_user_id'))
            ->whereNotExists($this->blockDirection($types, 'girl_user_id', 'boy_user_id'));
    }

    /**
     * @param  list<string>  $types
     * @return \Closure(QueryBuilder): void
     */
    private function blockDirection(array $types, string $blockerColumn, string $blockedColumn): \Closure
    {
        return static function (QueryBuilder $sub) use ($types, $blockerColumn, $blockedColumn): void {
            $sub->selectRaw('1')->from('user_interactions')
                ->whereColumn('user_interactions.user_id', 'chat_conversations.'.$blockerColumn)
                ->whereColumn('user_interactions.target_user_id', 'chat_conversations.'.$blockedColumn)
                ->whereIn('user_interactions.type', $types);
        };
    }

    /**
     * Constant number of queries for the page: counts and newest ids, report counts, blocks and (optional) previews.
     *
     * @param  Collection<int, ChatConversation>  $conversations
     * @return array{stats: array<int, object>, reports: array<int, object>, blocks: array<int, list<object>>, previews: array<int, object>|null}
     */
    private function hydrate(Collection $conversations, bool $withPreviews): array
    {
        $ids = $conversations->pluck('id')->all();
        if ($ids === []) {
            return ['stats' => [], 'reports' => [], 'blocks' => [], 'previews' => $withPreviews ? [] : null];
        }

        $stats = DB::table('chat_messages')->whereIn('conversation_id', $ids)->groupBy('conversation_id')
            ->selectRaw('conversation_id, COUNT(*) as message_count, MAX(id) as last_id')->get()->keyBy('conversation_id')->all();

        $reports = DB::table('user_report_messages as urm')
            ->join('user_reports as ur', 'ur.id', '=', 'urm.user_report_id')
            ->where('ur.is_sensitive', false)
            ->whereIn('urm.conversation_id', $ids)
            ->groupBy('urm.conversation_id')
            ->selectRaw("urm.conversation_id, COUNT(DISTINCT urm.user_report_id) as total, COUNT(DISTINCT CASE WHEN ur.status IN ('open', 'under_review') THEN urm.user_report_id END) as open_count")
            ->get()->keyBy('conversation_id')->all();

        $userIds = $conversations->flatMap(static fn (ChatConversation $c): array => [(int) $c->boy_user_id, (int) $c->girl_user_id])->unique()->values()->all();
        $blockRows = DB::table('user_interactions')->whereIn('type', ['block', 'chat_block'])
            ->whereIn('user_id', $userIds)->whereIn('target_user_id', $userIds)
            ->get(['user_id', 'target_user_id', 'type']);
        $blocks = [];
        foreach ($conversations as $conversation) {
            $blocks[(int) $conversation->id] = $blockRows->filter(static fn (object $block): bool => ((int) $block->user_id === (int) $conversation->boy_user_id && (int) $block->target_user_id === (int) $conversation->girl_user_id)
                || ((int) $block->user_id === (int) $conversation->girl_user_id && (int) $block->target_user_id === (int) $conversation->boy_user_id))->values()->all();
        }

        $previews = null;
        if ($withPreviews) {
            $lastIds = collect($stats)->pluck('last_id')->all();
            $previews = $lastIds === [] ? [] : DB::table('chat_messages')
                ->whereIn('conversation_id', $ids)->whereIn('id', $lastIds)
                ->get(['id', 'conversation_id', 'body', 'created_at', 'removed_at'])->keyBy('conversation_id')->all();
        }

        return ['stats' => $stats, 'reports' => $reports, 'blocks' => $blocks, 'previews' => $previews];
    }

    /**
     * @param  array{stats: array<int, object>, reports: array<int, object>, blocks: array<int, list<object>>, previews: array<int, object>|null}  $hydration
     * @return array<string, mixed>
     */
    private function row(ChatConversation $conversation, AdminUser $admin, array $hydration): array
    {
        $id = (int) $conversation->id;
        $count = (int) ($hydration['stats'][$id]->message_count ?? 0);
        $preview = $hydration['previews'][$id] ?? null;
        $report = $hydration['reports'][$id] ?? null;

        return [
            'id' => $id,
            'participants' => [
                'boy' => $this->participant($conversation->boy, (int) $conversation->boy_user_id, $admin),
                'girl' => $this->participant($conversation->girl, (int) $conversation->girl_user_id, $admin),
            ],
            'lastActivityAt' => $conversation->updated_at?->toISOString(),
            'messageCount' => $count,
            'status' => $this->statusOf($count > 0, $hydration['blocks'][$id] ?? []),
            'reports' => ['total' => (int) ($report->total ?? 0), 'open' => (int) ($report->open_count ?? 0)],
            'preview' => $preview === null ? null : Str::limit($this->displayBody($preview, $admin), 120),
            'lastMessageAt' => $preview !== null
                ? Carbon::parse($preview->created_at)->toISOString()
                : ($count > 0 ? $conversation->updated_at?->toISOString() : null),
        ];
    }

    /** @return array<string, mixed> */
    private function participant(?User $user, int $id, AdminUser $admin): array
    {
        return [
            'id' => $id,
            'name' => $user === null ? 'Deleted user' : ($user->name ?: 'Unnamed user'),
            'status' => $user?->status,
            'isVerified' => (bool) ($user?->is_verified ?? false),
            'photoUrl' => $user !== null && $user->profile_image_path !== null && $admin->hasPermission('users.view') && $admin->hasPermission('users.profile.view')
                ? route('admin.users.profile-image', ['user' => $id])
                : null,
            'profileUrl' => $user !== null && $admin->hasPermission('users.view') ? route('admin.users.show', ['user' => $id]) : null,
        ];
    }

    /** @param  list<object>  $blocks */
    private function statusOf(bool $hasMessages, array $blocks): string
    {
        $types = array_column(array_map(static fn (object $block): array => (array) $block, $blocks), 'type');
        if (in_array('block', $types, true)) {
            return 'blocked_all';
        }
        if (in_array('chat_block', $types, true)) {
            return 'blocked_chat';
        }

        return $hasMessages ? 'active' : 'empty';
    }

    /** @return list<object> */
    private function pairBlocks(int $boy, int $girl): array
    {
        return DB::table('user_interactions')
            ->whereIn('type', ['block', 'chat_block'])
            ->where(static function (QueryBuilder $nested) use ($boy, $girl): void {
                $nested->where(static fn (QueryBuilder $pair) => $pair->where('user_id', $boy)->where('target_user_id', $girl))
                    ->orWhere(static fn (QueryBuilder $pair) => $pair->where('user_id', $girl)->where('target_user_id', $boy));
            })
            ->orderBy('id')
            ->get(['user_id', 'target_user_id', 'type', 'created_at'])
            ->all();
    }

    /**
     * A removed message (its sender deleted the account) has no text left, unless it is retained as report evidence;
     * that text is for child safety reviewers only.
     */
    private function displayBody(object $row, AdminUser $admin): string
    {
        if ($row->removed_at === null) {
            return (string) $row->body;
        }

        return (string) $row->body !== '' && $this->canReadRetained($admin) ? (string) $row->body : __('chat.message.removed');
    }

    private function canReadRetained(AdminUser $admin): bool
    {
        return $admin->hasPermission(UserReport::CHILD_SAFETY_PERMISSION);
    }

    /** @return array<string, mixed> */
    private function messageRow(object $row, int $boyUserId, AdminUser $admin): array
    {
        return [
            'id' => (int) $row->id,
            'senderId' => (int) $row->sender_id,
            'side' => (int) $row->sender_id === $boyUserId ? 'boy' : 'girl',
            'type' => 'text',
            'body' => $this->displayBody($row, $admin),
            'createdAt' => Carbon::parse($row->created_at)->toISOString(),
            'deliveredAt' => $row->delivered_at === null ? null : Carbon::parse($row->delivered_at)->toISOString(),
            'readAt' => $row->read_at === null ? null : Carbon::parse($row->read_at)->toISOString(),
        ];
    }

    /**
     * Smallest chat_messages id created at or after $since, found by binary search over primary-key probes (created_at is
     * not indexed, ids grow with time). At most about 40 single-row index probes; returns null when there is none.
     */
    private function firstMessageIdSince(Carbon $since): ?int
    {
        $threshold = $since->copy()->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        $low = DB::table('chat_messages')->min('id');
        $max = DB::table('chat_messages')->max('id');
        if ($low === null || $max === null) {
            return null;
        }
        $low = (int) $low;
        $high = (int) $max + 1;

        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            $probe = DB::table('chat_messages')->where('id', '>=', $mid)->orderBy('id')->limit(1)->first(['id', 'created_at']);
            if ($probe === null) {
                $high = $mid;
            } elseif ((string) $probe->created_at >= $threshold) {
                $high = $mid;
            } else {
                $low = (int) $probe->id + 1;
            }
        }

        return $low > (int) $max ? null : $low;
    }
}
