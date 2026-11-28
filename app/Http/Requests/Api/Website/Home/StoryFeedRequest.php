<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;

final class StoryFeedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'in:all,following'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ];
    }
}
