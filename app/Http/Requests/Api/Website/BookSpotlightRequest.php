<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website;

use Illuminate\Foundation\Http\FormRequest;

final class BookSpotlightRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'dates' => ['required', 'array', 'min:1', 'max:30'],
            'dates.*' => ['required', 'date_format:Y-m-d', 'distinct'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:100', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ];
    }
}
