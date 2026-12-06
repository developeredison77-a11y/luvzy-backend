<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use Illuminate\Foundation\Http\FormRequest;

final class AcceptCallGiftRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'coins' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/', 'not_regex:/^auto-/i'],
        ];
    }
}
