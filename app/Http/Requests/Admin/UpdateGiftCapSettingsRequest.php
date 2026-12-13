<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Calls\GiftAmountPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateGiftCapSettingsRequest extends FormRequest
{
    private const MAX_CAP_COINS = 1000000;

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('gifts.settings.manage') ?? false;
    }

    public function rules(): array
    {
        $min = (int) config('call_gifts.min_coins');

        return [
            'per_sender_coins' => ['required', 'integer', 'min:'.$min, 'max:'.self::MAX_CAP_COINS],
            'per_pair_coins' => ['required', 'integer', 'min:'.$min, 'max:'.self::MAX_CAP_COINS, 'lte:per_sender_coins'],
            // Largest typed gift or gift request; the quick-pick packages are exempt. Omitted = unchanged.
            'manual_max_coins' => ['sometimes', 'required', 'integer', 'min:'.$min, 'max:'.GiftAmountPolicy::MANUAL_MAX_CEILING],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'per_pair_coins.lte' => 'The per-person limit cannot be higher than the per-sender daily limit.',
        ];
    }
}
