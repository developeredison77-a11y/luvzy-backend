<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Support\SupportChatService;
use Illuminate\Foundation\Http\FormRequest;

final class ReplySupportConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('support.manage') === true;
    }

    public function rules(): array
    {
        return ['body' => ['required', 'string', 'max:'.SupportChatService::MAX_LENGTH]];
    }

    public function messages(): array
    {
        return ['body.required' => 'Type a reply first.'];
    }
}
