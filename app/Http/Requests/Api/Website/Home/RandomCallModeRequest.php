<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;

final class RandomCallModeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['mode' => ['sometimes', 'in:video,audio']];
    }
}
