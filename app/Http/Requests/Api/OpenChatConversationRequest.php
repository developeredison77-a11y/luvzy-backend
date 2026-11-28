<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

final class OpenChatConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        // Either the member's id (mobile app) or their website handle ("meera-nair-k7x9q2mb").
        return [
            'participant_id' => ['required_without:participant', 'integer', 'min:1'],
            'participant' => ['required_without:participant_id', 'string', 'max:80', 'regex:/\A[A-Za-z0-9-]+\z/'],
        ];
    }
}
