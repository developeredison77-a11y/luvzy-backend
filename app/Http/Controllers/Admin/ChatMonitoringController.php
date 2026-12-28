<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminChatIndexRequest;
use App\Http\Requests\Admin\AdminChatMessagesRequest;
use App\Http\Requests\Admin\AdminChatSearchRequest;
use App\Models\AdminUser;
use App\Models\ChatConversation;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\AdminMfaService;
use App\Services\Admin\ChatMonitoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only: no chat events, notifications, receipts or conversation writes happen here. */
final class ChatMonitoringController extends Controller
{
    private const AUDIT_DEDUP_SECONDS = 600;

    public function __construct(
        private readonly ChatMonitoringService $monitoring,
        private readonly AdminAuditService $audit,
        private readonly AdminMfaService $mfa,
    ) {}

    public function index(AdminChatIndexRequest $request): Response
    {
        $admin = $request->user('admin');
        $filters = $request->filters();
        $canEvidence = $admin->hasPermission('conversations.evidence.view');
        $recent = ! AdminMfaService::enforced() || $this->mfa->sessionIsRecent($request, $admin, AdminMfaService::recentMinutes());
        $withPreviews = $canEvidence && $recent;

        $cursor = $request->paginationCursor();
        if ($cursor === null) {
            // A forged or malformed cursor must open the first page instead of reaching Laravel's cursor decoder.
            request()->query->remove('cursor');
        }
        $result = $this->monitoring->list($admin, $filters, $withPreviews, $cursor);
        $page = $result['page'];

        if ($withPreviews && $page['data'] !== []) {
            $ids = array_map(static fn (array $row): int => $row['id'], $page['data']);
            if (Cache::add('chatmon:audit:'.$admin->getKey().':previews:'.sha1(implode(',', $ids)), 1, self::AUDIT_DEDUP_SECONDS)) {
                $this->audit->record($request, 'conversations.previews_viewed', 'succeeded', $admin, ChatConversation::class, null, null, null, ['conversation_ids' => $ids]);
            }
        }

        return Inertia::render('Admin/ChatMonitoring/Index', [
            'conversations' => $page,
            'filters' => $filters,
            'stats' => $this->monitoring->stats(),
            'can' => $this->can($admin),
            'previewsLocked' => $canEvidence && ! $recent,
            'confirmUrl' => $canEvidence && ! $recent
                ? route('admin.mfa.confirm', ['intended' => AdminMfaService::safeIntended($request->getRequestUri())], false)
                : null,
            'nameMatchesCapped' => $result['nameMatchesCapped'],
        ]);
    }

    public function show(AdminChatIndexRequest $request, ChatConversation $conversation): Response
    {
        $admin = $request->user('admin');
        $canEvidence = $admin->hasPermission('conversations.evidence.view');
        $recent = ! AdminMfaService::enforced() || $this->mfa->sessionIsRecent($request, $admin, AdminMfaService::recentMinutes());
        $this->audit->record($request, 'conversations.viewed', 'succeeded', $admin, ChatConversation::class, $conversation->getKey());
        $message = $request->query('message');

        return Inertia::render('Admin/ChatMonitoring/Show', [
            'detail' => $this->monitoring->detail($conversation, $admin, $canEvidence && $recent),
            'anchorMessageId' => is_string($message) && ctype_digit($message) && strlen($message) <= 18 && (int) $message > 0 ? (int) $message : null,
            'can' => $this->can($admin),
            'contentLocked' => $canEvidence && ! $recent,
            'confirmUrl' => $canEvidence && ! $recent
                ? route('admin.mfa.confirm', ['intended' => AdminMfaService::safeIntended($request->getRequestUri())], false)
                : null,
        ]);
    }

    public function messages(AdminChatMessagesRequest $request, ChatConversation $conversation): JsonResponse
    {
        $admin = $request->user('admin');
        $before = $request->filled('before_id') ? $request->integer('before_id') : null;
        $after = $request->filled('after_id') ? $request->integer('after_id') : null;
        $around = $request->filled('around') ? $request->integer('around') : null;

        $payload = $this->monitoring->messages($conversation, $admin, $before, $after, $around, $request->filled('limit') ? $request->integer('limit') : 30, $admin->hasPermission('reports.review'));

        if (Cache::add('chatmon:audit:'.$admin->getKey().':'.$conversation->getKey().':view', 1, self::AUDIT_DEDUP_SECONDS)) {
            $mode = $around !== null ? 'around' : ($after !== null ? 'after' : ($before !== null ? 'before' : 'latest'));
            $this->audit->record($request, 'conversations.messages_viewed', 'succeeded', $admin, ChatConversation::class, $conversation->getKey(), null, null, ['mode' => $mode, 'anchor_id' => $around ?? $after ?? $before]);
        }

        return $this->privateJson($payload);
    }

    public function search(AdminChatSearchRequest $request, ChatConversation $conversation): JsonResponse
    {
        $admin = $request->user('admin');
        $term = $request->string('q')->toString();
        $sender = $request->filled('sender_id') ? $request->integer('sender_id') : null;
        $from = $request->filled('from') ? $request->string('from')->toString() : null;
        $to = $request->filled('to') ? $request->string('to')->toString() : null;

        $payload = $this->monitoring->search($conversation, $admin, $term, $sender, $from, $to, $request->filled('before_id') ? $request->integer('before_id') : null);

        if (Cache::add('chatmon:audit:'.$admin->getKey().':'.$conversation->getKey().':search', 1, self::AUDIT_DEDUP_SECONDS)) {
            $this->audit->record($request, 'conversations.messages_searched', 'succeeded', $admin, ChatConversation::class, $conversation->getKey(), null, null, [
                'term_length' => mb_strlen($term),
                'sender_filter' => $sender !== null,
                'has_date' => $from !== null || $to !== null,
            ]);
        }

        return $this->privateJson($payload);
    }

    /** @return array<string, bool> */
    private function can(AdminUser $admin): array
    {
        return [
            'viewMessages' => $admin->hasPermission('conversations.evidence.view'),
            'viewUsers' => $admin->hasPermission('users.view'),
            'viewProfilePhotos' => $admin->hasPermission('users.profile.view'),
            'reviewReports' => $admin->hasPermission('reports.review'),
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private function privateJson(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }
}
