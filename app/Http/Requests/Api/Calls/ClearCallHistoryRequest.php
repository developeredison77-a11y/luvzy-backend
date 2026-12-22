<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use Illuminate\Foundation\Http\FormRequest;

final class ClearCallHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'up_to_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
