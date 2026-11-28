<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use Illuminate\Foundation\Http\FormRequest;

final class EndCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'in:hangup,connection_lost']];
    }
}
