<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Message content window of one conversation: restricted evidence permission. */
final class AdminChatMessagesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('conversations.evidence.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'before_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'prohibits:after_id,around'],
            'after_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'prohibits:before_id,around'],
            'around' => ['sometimes', 'nullable', 'integer', 'min:1', 'prohibits:before_id,after_id'],
            'limit' => ['sometimes', 'nullable', 'integer', 'between:10,50'],
        ];
    }
}
