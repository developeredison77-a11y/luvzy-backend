<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Safety;

use App\Models\CallSession;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\StoryComment;
use App\Models\UserReport;
use App\Services\Stories\StoryAccessService;
use App\Support\Safety\ReportCategories;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreUserReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'user_id' => [
                'required', 'integer', 'exists:users,id',
                fn (string $attribute, mixed $value, \Closure $fail) => (int) $value === (int) $this->user()?->getKey()
                    ? $fail(__('validation.safety.report_self'))
                    : null,
            ],
            'category' => ['required', 'string', 'in:'.implode(',', ReportCategories::memberCategories())],
            'source' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', UserReport::SOURCES)],
            'call_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'story_comment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'details' => ['nullable', 'string', 'max:1000'],
            'block' => ['sometimes', 'boolean'],
            'block_scope' => ['sometimes', 'nullable', 'string', 'in:chat,all'],
            'conversation_id' => ['nullable', 'integer', 'required_with:message_ids'],
            'message_ids' => ['nullable', 'array', 'max:20'],
            'message_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'category.required' => __('validation.safety.report_category'),
            'category.in' => __('validation.safety.report_category'),
        ];
    }

    /**
     * Evidence must belong to the two members: a call between them, a story comment the reported member wrote on a story
     * the reporter can see, and a conversation of the pair with messages the reported member sent.
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->checkCall($validator);
            $this->checkStoryComment($validator);
        }, function (Validator $validator): void {
            $conversationId = $this->input('conversation_id');
            $messageIds = $this->input('message_ids');
            if ($validator->errors()->isNotEmpty() || $conversationId === null) {
                return;
            }

            $reporterId = (int) $this->user()->getKey();
            $reportedId = (int) $this->input('user_id');
            $conversation = ChatConversation::query()->whereKey((int) $conversationId)
                ->where(fn ($pair) => $pair->where(fn ($a) => $a->where('boy_user_id', $reporterId)->where('girl_user_id', $reportedId))
                    ->orWhere(fn ($b) => $b->where('girl_user_id', $reporterId)->where('boy_user_id', $reportedId)))
                ->exists();
            if (! $conversation) {
                $validator->errors()->add('conversation_id', __('validation.safety.report_conversation'));

                return;
            }

            if (! is_array($messageIds) || $messageIds === []) {
                return;
            }

            $valid = ChatMessage::query()->where('conversation_id', (int) $conversationId)->where('sender_id', $reportedId)
                ->whereIn('id', array_map('intval', $messageIds))->count();
            if ($valid !== count($messageIds)) {
                $validator->errors()->add('message_ids', __('validation.safety.report_messages'));
            }
        }];
    }

    private function checkCall(Validator $validator): void
    {
        $callId = $this->input('call_id');
        if ($callId === null) {
            return;
        }

        $reporterId = (int) $this->user()->getKey();
        $reportedId = (int) $this->input('user_id');
        $exists = CallSession::query()->whereKey((int) $callId)
            ->where(fn ($pair) => $pair->where(fn ($a) => $a->where('caller_id', $reporterId)->where('callee_id', $reportedId))
                ->orWhere(fn ($b) => $b->where('callee_id', $reporterId)->where('caller_id', $reportedId)))
            ->exists();
        if (! $exists) {
            $validator->errors()->add('call_id', __('validation.safety.report_call'));
        }
    }

    private function checkStoryComment(Validator $validator): void
    {
        $commentId = $this->input('story_comment_id');
        if ($commentId === null) {
            return;
        }

        $comment = StoryComment::query()->with('story')->find((int) $commentId);
        if ($comment === null || $comment->story === null || (int) $comment->user_id !== (int) $this->input('user_id')
            || ! app(StoryAccessService::class)->mayView($this->user(), $comment->story, false)) {
            $validator->errors()->add('story_comment_id', __('validation.safety.report_comment'));
        }
    }
}
