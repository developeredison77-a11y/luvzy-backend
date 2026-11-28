<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\SupportConversation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateSupportConversationStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('support.manage') === true;
    }

    public function rules(): array
    {
        return ['status' => ['required', Rule::in([SupportConversation::OPEN, SupportConversation::RESOLVED])]];
    }
}
