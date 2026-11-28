<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Events\AdminContactRequestsUpdated;
use App\Events\MemberPageUpdated;
use App\Models\AdminUser;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notifications\MemberNotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Contact requests (/contact-us): a member sends a subject and a message, and the request becomes a chat with the
 * LUVZY team. A member only ever reaches their own requests, and team replies are shown to members as
 * "LUVZY Support" (the admin's name stays internal).
 */
final class SupportChatService
{
    /** Member messages in a row without a team reply before the member has to wait (stops flooding the inbox). */
    public const MAX_UNANSWERED = 10;

    /** Open requests a member may have at once. */
    public const MAX_OPEN_REQUESTS = 5;

    public const THREAD_LIMIT = 200;

    public const LIST_LIMIT = 50;

    public const SUBJECT_MIN = 3;

    public const SUBJECT_MAX = 120;

    public const MESSAGE_MIN = 10;

    public const MAX_LENGTH = 2000;

    public function __construct(private readonly MemberNotificationService $notifications) {}

    /** @return list<array<string, mixed>> the member's requests, latest activity first */
    public function memberRequests(User $member): array
    {
        return SupportConversation::query()->where('user_id', $member->getKey())
            ->withCount(['messages as unread_count' => fn ($query) => $query->where('sender_type', SupportMessage::FROM_TEAM)->whereNull('read_at')])
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit(self::LIST_LIMIT)->get()
            ->map(function (SupportConversation $request): array {
                $last = SupportMessage::query()->where('support_conversation_id', $request->id)->latest('id')->first(['body', 'sender_type']);

                return [
                    'reference' => $request->reference,
                    'subject' => $request->subject,
                    'topic' => $request->topic,
                    'status' => $request->status,
                    'unread_count' => (int) $request->unread_count,
                    'replied' => $last?->sender_type === SupportMessage::FROM_TEAM,
                    'last_message' => $last ? Str::limit($last->body, 140) : null,
                    'last_message_at' => $request->last_message_at?->toIso8601String(),
                    'created_at' => $request->created_at?->toIso8601String(),
                ];
            })->values()->all();
    }

    /** The member's own request by its public reference; 404 for anyone else's. */
    public function ownedRequest(User $member, string $reference): SupportConversation
    {
        return SupportConversation::query()->where('user_id', $member->getKey())->where('reference', $reference)->firstOrFail();
    }

    /** @return array<string, mixed> */
    public function memberThread(SupportConversation $request): array
    {
        return [
            'reference' => $request->reference,
            'subject' => $request->subject,
            'topic' => $request->topic,
            'status' => $request->status,
            'unread_count' => $this->unreadFor($request, SupportMessage::FROM_TEAM),
            'created_at' => $request->created_at?->toIso8601String(),
            'messages' => $this->latest($request)->map(fn (SupportMessage $message): array => $this->forMember($message))->all(),
        ];
    }

    /** `$topic` is one of SupportConversation::TOPICS (the API requires it; null only for internal callers). */
    public function createRequest(User $member, string $subject, string $message, ?string $topic = null): SupportConversation
    {
        $topic = $topic !== null && array_key_exists($topic, SupportConversation::TOPICS) ? $topic : null;
        $subject = self::cleanSubject($subject);
        $message = self::clean($message, 'message', self::MESSAGE_MIN);

        $request = DB::transaction(function () use ($member, $subject, $message, $topic): SupportConversation {
            // Serialises a member's own submissions so the open-request cap holds.
            User::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $open = SupportConversation::query()->where('user_id', $member->getKey())->where('status', SupportConversation::OPEN)->count();
            if ($open >= self::MAX_OPEN_REQUESTS) {
                throw ValidationException::withMessages(['subject' => __('errors.support.open_requests_limit_new', ['max' => self::MAX_OPEN_REQUESTS])]);
            }

            $request = SupportConversation::query()->create([
                'user_id' => $member->getKey(),
                'subject' => $subject,
                'topic' => $topic,
                'status' => SupportConversation::OPEN,
            ]);
            $first = SupportMessage::query()->create([
                'support_conversation_id' => $request->id,
                'sender_type' => SupportMessage::FROM_MEMBER,
                'body' => $message,
            ]);
            $request->forceFill(['last_message_at' => $first->created_at])->save();

            return $request;
        }, 3);

        $this->announceToTeam($request);

        return $request;
    }

    public function sendFromMember(User $member, SupportConversation $request, string $body): SupportMessage
    {
        $body = self::clean($body, 'body');

        $message = DB::transaction(function () use ($member, $request, $body): SupportMessage {
            // The member's row first (as in createRequest), then the request row (as in a team reply), then messages.
            User::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $locked = SupportConversation::query()->where('user_id', $member->getKey())->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            // Writing on a resolved request reopens it, so it counts against the open-request cap.
            if ($locked->status !== SupportConversation::OPEN
                && SupportConversation::query()->where('user_id', $member->getKey())->where('status', SupportConversation::OPEN)->count() >= self::MAX_OPEN_REQUESTS) {
                throw ValidationException::withMessages(['body' => __('errors.support.open_requests_limit_reply', ['max' => self::MAX_OPEN_REQUESTS])]);
            }

            $recent = SupportMessage::query()->where('support_conversation_id', $locked->id)
                ->latest('id')->limit(self::MAX_UNANSWERED)->pluck('sender_type');
            if ($recent->count() === self::MAX_UNANSWERED && $recent->every(fn (string $sender): bool => $sender === SupportMessage::FROM_MEMBER)) {
                throw ValidationException::withMessages(['body' => __('errors.support.wait_for_reply')]);
            }

            $message = SupportMessage::query()->create([
                'support_conversation_id' => $locked->id,
                'sender_type' => SupportMessage::FROM_MEMBER,
                'body' => $body,
            ]);
            $locked->forceFill([
                'status' => SupportConversation::OPEN,
                'last_message_at' => $message->created_at,
                'resolved_at' => null,
                'resolved_by_admin_id' => null,
            ])->save();

            return $message;
        }, 3);

        $this->announceToTeam($request);

        return $message;
    }

    /**
     * Marks the team's replies as read by the member; returns how many changed. The "Support replied" notification is
     * read too: it is only re-sent while no unread one exists, so leaving it unread would hide the next reply.
     */
    public function markReadByMember(User $member, SupportConversation $request): int
    {
        UserNotification::query()->where('user_id', $member->getKey())->where('dedupe_key', self::replyNotificationKey($request))
            ->whereNull('read_at')->update(['read_at' => now()]);
        $changed = $this->markRead($request, SupportMessage::FROM_TEAM);
        if ($changed > 0) {
            // The team's ticks (Seen) update without a reload.
            $this->announceToTeam($request);
        }

        return $changed;
    }

    public static function replyNotificationKey(SupportConversation $request): string
    {
        return 'support-reply:'.$request->getKey();
    }

    public function reply(AdminUser $admin, SupportConversation $request, string $body): SupportMessage
    {
        $body = self::clean($body, 'body');

        $message = DB::transaction(function () use ($admin, $request, $body): SupportMessage {
            $locked = SupportConversation::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            $message = SupportMessage::query()->create([
                'support_conversation_id' => $locked->id,
                'sender_type' => SupportMessage::FROM_TEAM,
                'admin_user_id' => $admin->getKey(),
                'body' => $body,
            ]);
            // Answering means the team has read everything the member sent before it.
            $this->markRead($locked, SupportMessage::FROM_MEMBER);
            $locked->forceFill(['last_message_at' => $message->created_at])->save();

            return $message;
        }, 3);

        $memberId = (int) $request->user_id;
        // Fixed catalogue text: stored in English plus its keys, so the member sees it in their own language.
        $this->notifications->notifyKey(
            $memberId,
            'notifications.support.reply_title',
            'notifications.support.reply_message',
            ['subject' => Str::limit($request->subject, 60)],
            'support.reply',
            ['path' => '/contact-us/'.$request->reference, 'request_reference' => $request->reference],
            self::replyNotificationKey($request),
            null,
            true,
        );
        $this->announceToMember($memberId);
        $this->announceToTeam($request);

        return $message;
    }

    public function markReadByTeam(SupportConversation $request): int
    {
        $changed = $this->markRead($request, SupportMessage::FROM_MEMBER);
        if ($changed > 0) {
            $this->announceToMember((int) $request->user_id);
            $this->announceToTeam($request);
        }

        return $changed;
    }

    public function setStatus(AdminUser $admin, SupportConversation $request, string $status): void
    {
        $request->forceFill($status === SupportConversation::RESOLVED
            ? ['status' => SupportConversation::RESOLVED, 'resolved_at' => now(), 'resolved_by_admin_id' => $admin->getKey()]
            : ['status' => SupportConversation::OPEN, 'resolved_at' => null, 'resolved_by_admin_id' => null])->save();
        $this->announceToMember((int) $request->user_id);
        $this->announceToTeam($request);
    }

    /** @return Collection<int, SupportMessage> */
    public function latest(SupportConversation $request): Collection
    {
        return SupportMessage::query()->with('admin:id,name')->where('support_conversation_id', $request->id)
            ->latest('id')->limit(self::THREAD_LIMIT)->get()->reverse()->values();
    }

    public function unreadFor(SupportConversation $request, string $sender): int
    {
        return SupportMessage::query()->where('support_conversation_id', $request->id)
            ->where('sender_type', $sender)->whereNull('read_at')->count();
    }

    /** @return array<string, mixed> */
    public function forMember(SupportMessage $message): array
    {
        return [
            'id' => $message->id,
            'mine' => $message->sender_type === SupportMessage::FROM_MEMBER,
            'sender' => $message->sender_type === SupportMessage::FROM_MEMBER ? 'you' : __('help.support.team_name'),
            'body' => $message->body,
            'created_at' => $message->created_at?->toIso8601String(),
            'read_at' => $message->read_at?->toIso8601String(),
        ];
    }

    /** Trims the text and removes control characters other than line breaks and tabs; checks the cleaned length. */
    public static function clean(string $text, string $field = 'body', int $min = 1): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $text = trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text));
        if ($text === '') {
            throw ValidationException::withMessages([$field => $field === 'body' ? __('errors.support.body_required') : __('errors.support.field_required', ['field' => self::fieldLabel($field)])]);
        }
        if (mb_strlen($text) < $min) {
            throw ValidationException::withMessages([$field => __('errors.support.field_min', ['field' => self::fieldLabel($field), 'min' => $min])]);
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw ValidationException::withMessages([$field => __('errors.support.field_max', ['field' => self::fieldLabel($field), 'max' => self::MAX_LENGTH])]);
        }

        return $text;
    }

    /** The field's name as a translatable word for "Your {field} must be ..." (only body and message are used). */
    private static function fieldLabel(string $field): string
    {
        return $field === 'body' ? __('errors.support.field_body') : __('errors.support.field_message');
    }

    /** One line: every control character (line breaks too) becomes a space, and runs of spaces collapse. */
    public static function cleanSubject(string $subject): string
    {
        $subject = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\p{Cc}/u', ' ', $subject)));
        if ($subject === '') {
            throw ValidationException::withMessages(['subject' => __('errors.support.subject_required')]);
        }
        if (mb_strlen($subject) < self::SUBJECT_MIN) {
            throw ValidationException::withMessages(['subject' => __('errors.support.subject_min', ['min' => self::SUBJECT_MIN])]);
        }
        if (mb_strlen($subject) > self::SUBJECT_MAX) {
            throw ValidationException::withMessages(['subject' => __('errors.support.subject_max', ['max' => self::SUBJECT_MAX])]);
        }

        return $subject;
    }

    private function markRead(SupportConversation $request, string $sender): int
    {
        return SupportMessage::query()->where('support_conversation_id', $request->id)
            ->where('sender_type', $sender)->whereNull('read_at')->update(['read_at' => now()]);
    }

    private function announceToMember(int $memberId): void
    {
        try {
            event(new MemberPageUpdated($memberId, ['support']));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function announceToTeam(SupportConversation $request): void
    {
        try {
            event(new AdminContactRequestsUpdated((int) $request->getKey()));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
