<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;

final class CreateCommunityPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return ['body' => ['required', 'string', 'min:1', 'max:240']];
    }
}
