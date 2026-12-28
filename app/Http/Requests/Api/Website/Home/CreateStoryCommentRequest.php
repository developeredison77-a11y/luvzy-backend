<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use App\Rules\SafeMemberText;
use Illuminate\Foundation\Http\FormRequest;

final class CreateStoryCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    protected function prepareForValidation(): void
    {
        // The controller stores the text without tags, so check it that way: tags must not split a number or a phrase.
        $body = $this->input('body');
        if (is_string($body) && trim(strip_tags($body)) !== '') {
            $this->merge(['body' => strip_tags($body)]);
        }
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:1', 'max:240', new SafeMemberText],
            'idempotency_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }
}
