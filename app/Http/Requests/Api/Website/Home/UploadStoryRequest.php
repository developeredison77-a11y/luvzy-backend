<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UploadStoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'media' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/webm', 'max:35840'],
            'caption' => ['nullable', 'string', 'max:240'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->sometimes('media', ['image', 'max:1536', 'dimensions:max_width=4096,max_height=4096'], fn (): bool => str_starts_with((string) $this->file('media')?->getMimeType(), 'image/'));
    }
}
