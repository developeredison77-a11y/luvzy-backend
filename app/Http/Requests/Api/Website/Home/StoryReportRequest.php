<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;

final class StoryReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'category' => ['required', 'in:inappropriate_media,nudity,harassment,spam,fake_or_misleading,other'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
