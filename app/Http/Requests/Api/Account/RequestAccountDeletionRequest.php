<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Account;

use Illuminate\Foundation\Http\FormRequest;

final class RequestAccountDeletionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->status, ['active', 'suspended'], true);
    }

    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', 'in:DELETE'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
