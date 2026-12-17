<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\ChatConversation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Search inside one conversation: restricted evidence permission. */
final class AdminChatSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('conversations.evidence.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'sender_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'before_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $conversation = $this->route('conversation');
            if (! $conversation instanceof ChatConversation || ! $this->filled('sender_id')) {
                return;
            }
            if (! in_array($this->integer('sender_id'), [(int) $conversation->boy_user_id, (int) $conversation->girl_user_id], true)) {
                $validator->errors()->add('sender_id', 'The sender is not a member of this conversation.');
            }
        });
    }
}
