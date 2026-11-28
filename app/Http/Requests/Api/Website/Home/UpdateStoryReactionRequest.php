<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateStoryReactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'reaction' => ['nullable', 'required_if:active,true', 'in:❤️,😂,😮,😍,😢,🔥'],
            'active' => ['required', 'boolean'],
        ];
    }
}
