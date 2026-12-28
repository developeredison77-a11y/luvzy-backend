<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Legal;

use Illuminate\Foundation\Http\FormRequest;

final class AcceptMemberTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'terms_of_service_version' => ['required', 'string', 'max:40'],
            'community_guidelines_version' => ['required', 'string', 'max:40'],
        ];
    }
}
