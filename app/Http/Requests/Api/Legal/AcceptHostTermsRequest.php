<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Legal;

use Illuminate\Foundation\Http\FormRequest;

final class AcceptHostTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'max:40'],
            'accepted' => ['required', 'accepted'],
        ];
    }

}
