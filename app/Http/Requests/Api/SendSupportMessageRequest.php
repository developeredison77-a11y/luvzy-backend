<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Services\Support\SupportChatService;
use Illuminate\Foundation\Http\FormRequest;

final class SendSupportMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return ['body' => ['required', 'string', 'max:'.SupportChatService::MAX_LENGTH]];
    }

    public function messages(): array
    {
        return [
            'body.required' => __('errors.support.body_required'),
            'body.max' => __('validation.support.body_max', ['max' => SupportChatService::MAX_LENGTH]),
        ];
    }
}
