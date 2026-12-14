<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use App\Http\Requests\Api\Calls\Concerns\GiftRequestRules;
use Illuminate\Foundation\Http\FormRequest;

final class AcceptCallGiftRequestRequest extends FormRequest
{
    use GiftRequestRules;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** The amount is the request's own snapshot: the body only carries the idempotency key. */
    public function rules(): array
    {
        return $this->legacyCoinsRule() + [
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/', 'not_regex:/^auto-/i'],
        ];
    }
}
