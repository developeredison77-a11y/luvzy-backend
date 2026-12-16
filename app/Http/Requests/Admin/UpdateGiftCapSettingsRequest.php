<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Gift;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateGiftCapSettingsRequest extends FormRequest
{
    private const MAX_CAP_COINS = 1000000;

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('gifts.settings.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'per_sender_coins' => ['required', 'integer', 'min:1', 'max:'.self::MAX_CAP_COINS],
            'per_pair_coins' => ['required', 'integer', 'min:1', 'max:'.self::MAX_CAP_COINS, 'lte:per_sender_coins'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * Every active gift must fit inside both caps: a cap below the dearest active gift would make that gift impossible to send.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $dearest = (int) Gift::query()->where('is_active', true)->max('coin_price');
            if ($dearest < 1) {
                return;
            }
            foreach (['per_sender_coins' => 'per-boy', 'per_pair_coins' => 'per-pair'] as $field => $label) {
                if ((int) $this->input($field) < $dearest) {
                    $validator->errors()->add($field, "The {$label} daily limit cannot be lower than the most expensive active gift (".number_format($dearest).' coins), or that gift could never be sent. Raise the limit, or lower the price of or deactivate that gift first.');
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'per_pair_coins.lte' => 'The per-person limit cannot be higher than the per-sender daily limit.',
        ];
    }
}
