<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use App\Http\Requests\Api\Calls\Concerns\GiftRequestRules;
use Illuminate\Foundation\Http\FormRequest;

final class CreateCallGiftRequestRequest extends FormRequest
{
    use GiftRequestRules;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return $this->legacyCoinsRule() + [
            'gift_id' => ['required', 'integer', 'min:1', self::wholeNumber()],
        ];
    }
}
