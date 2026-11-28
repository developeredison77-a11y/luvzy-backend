<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReplySupportConversationRequest;
use App\Http\Requests\Admin\UpdateSupportConversationStatusRequest;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSetting;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Admin\AdminAuditService;
use App\Services\HostCallPlanSelectionService;
use App\Services\Support\SupportChatService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** Admin "Contact Requests": members' /contact-us requests and their chats. Requires `support.manage` (route middleware). */
final class ContactRequestController extends Controller
{
    public function __construct(private readonly SupportChatService $support) {}

    public function index(Request $request): Response
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');
        $status = in_array($request->query('status'), ['open', 'resolved', 'all'], true) ? (string) $request->query('status') : 'open';
        $search = is_string($request->query('search')) ? Str::limit(trim($request->query('search')), 80, '') : '';

        $requests = SupportConversation::query()
            ->with(['user:id,name', 'user.profile:id,user_id,account_type'])
            ->withCount(['messages as unread_count' => fn ($query) => $query->where('sender_type', SupportMessage::FROM_MEMBER)->whereNull('read_at')])
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($search !== '', function ($query) use ($search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $query->where(function ($nested) use ($search, $term): void {
                    // A member may quote their request reference (SR-XXXXXXXX), matched exactly, case-insensitively.
                    $nested->where('subject', 'like', '%'.$term.'%')
                        ->orWhere('reference', strtoupper($search))
                        ->orWhereHas('user', function ($user) use ($search, $term): void {
                            ctype_digit($search) ? $user->whereKey((int) $search) : $user->where('name', 'like', '%'.$term.'%');
                        });
                });
            })
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(function (SupportConversation $conversation): array {
                $last = SupportMessage::query()->where('support_conversation_id', $conversation->id)->latest('id')->first(['body', 'sender_type']);

                return [
                    'id' => $conversation->id,
                    'reference' => $conversation->reference,
                    'subject' => $conversation->subject,
                    'topic' => SupportConversation::topicLabel($conversation->topic),
                    'memberId' => $conversation->user_id,
                    'memberName' => $conversation->user?->name ?? 'Deleted member',
                    'memberRole' => $conversation->user?->profile?->account_type,
                    'status' => $conversation->status,
                    'unreadCount' => (int) $conversation->unread_count,
                    'lastMessage' => $last ? Str::limit($last->body, 120) : null,
                    'lastFromTeam' => $last?->sender_type === SupportMessage::FROM_TEAM,
                    'lastMessageAt' => $conversation->last_message_at?->toIso8601String(),
                ];
            });

        return Inertia::render('Admin/ContactRequests/Index', [
            'requests' => $requests,
            'filters' => ['status' => $status, 'search' => $search],
            'can' => ['viewMember' => $admin->hasPermission('users.view')],
        ]);
    }

    public function show(Request $request, SupportConversation $contactRequest): Response
    {
        // Opening the request marks the member's messages as read (they see "Seen").
        $this->support->markReadByTeam($contactRequest);
        $contactRequest->load(['user.profile:id,user_id,account_type,city', 'user.hostCallPlan:id,name']);
        $member = $contactRequest->user;
        /** @var AdminUser $admin */
        $admin = $request->user('admin');

        $plan = null;
        if ($member !== null && $member->profile?->account_type === 'girl') {
            $interval = (int) (HostCallPlanSetting::query()->find(1)?->minimum_change_interval_days ?? 7);
            $plan = [
                'id' => $member->host_call_plan_id === null ? null : (int) $member->host_call_plan_id,
                'name' => $member->hostCallPlan?->name,
                'isPaidHost' => (bool) $member->is_paid_host,
                'selectedAt' => $member->host_plan_selected_at?->toIso8601String(),
                'nextChangeAt' => HostCallPlanSelectionService::nextChangeAt($member, $interval)?->toIso8601String(),
                'intervalDays' => $interval,
                'options' => HostCallPlan::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name'])
                    ->map(fn (HostCallPlan $option): array => ['id' => $option->id, 'name' => $option->name])->all(),
            ];
        }

        return Inertia::render('Admin/ContactRequests/Show', [
            'request' => [
                'id' => $contactRequest->id,
                'reference' => $contactRequest->reference,
                'subject' => $contactRequest->subject,
                'topic' => SupportConversation::topicLabel($contactRequest->topic),
                'status' => $contactRequest->status,
                'createdAt' => $contactRequest->created_at?->toIso8601String(),
                'resolvedAt' => $contactRequest->resolved_at?->toIso8601String(),
                'member' => $member ? [
                    'id' => $member->id,
                    'name' => $member->name,
                    'role' => $member->profile?->account_type,
                    'city' => $member->profile?->city,
                    'status' => $member->status,
                    'hostPlan' => $plan,
                ] : null,
                'messages' => $this->support->latest($contactRequest)->map(fn (SupportMessage $message): array => [
                    'id' => $message->id,
                    'fromTeam' => $message->sender_type === SupportMessage::FROM_TEAM,
                    'adminName' => $message->sender_type === SupportMessage::FROM_TEAM ? ($message->admin?->name ?? 'Former administrator') : null,
                    'body' => $message->body,
                    'createdAt' => $message->created_at?->toIso8601String(),
                    'readAt' => $message->read_at?->toIso8601String(),
                ])->all(),
            ],
            'can' => [
                'viewMember' => $admin->hasPermission('users.view'),
                'manageHostPlan' => $admin->hasPermission('users.update'),
            ],
        ]);
    }

    public function reply(ReplySupportConversationRequest $request, SupportConversation $contactRequest, AdminAuditService $audit): RedirectResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');
        $message = $this->support->reply($admin, $contactRequest, (string) $request->validated('body'));
        // The reply text stays in the chat; the audit trail records who answered and when. ("message"/"body" keys are
        // redacted by AdminAuditService, hence `reply_id`.)
        $audit->record($request, 'support.reply', 'success', $admin, 'support_conversation', $contactRequest->id, null, null, ['reply_id' => $message->id]);

        return back()->with('success', 'Reply sent.');
    }

    public function updateStatus(UpdateSupportConversationStatusRequest $request, SupportConversation $contactRequest, AdminAuditService $audit): RedirectResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');
        $before = $contactRequest->status;
        $after = (string) $request->validated('status');
        $this->support->setStatus($admin, $contactRequest, $after);
        $audit->record($request, 'support.status', 'success', $admin, 'support_conversation', $contactRequest->id, null, ['status' => $before], ['status' => $after]);

        return back()->with('success', $after === SupportConversation::RESOLVED ? 'Request marked as resolved.' : 'Request reopened.');
    }
}
