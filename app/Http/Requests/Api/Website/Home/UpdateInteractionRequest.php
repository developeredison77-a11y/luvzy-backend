<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateInteractionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'in:like,interest,follow,block'],
            'active' => ['required', 'boolean'],
        ];
    }
}
