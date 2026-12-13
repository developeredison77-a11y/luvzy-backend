<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Safety;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreUserReportRequest extends FormRequest
{
    /** Categories the admin reports workflow stores and displays (matches its seeded reports) plus `other`. */
    public const CATEGORIES = ['spam', 'harassment', 'impersonation', 'inappropriate_content', 'other'];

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
            'category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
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

    /** The conversation must be between the reporter and the reported member, and every message must be one they sent. */
    public function after(): array
    {
        return [function (Validator $validator): void {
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
}
