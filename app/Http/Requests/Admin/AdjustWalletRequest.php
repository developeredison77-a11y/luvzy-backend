<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\WalletAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class AdjustWalletRequest extends FormRequest
{
    private const MAX_UNITS = 1000000000000;

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('wallets.adjust') ?? false;
    }

    public function rules(): array
    {
        return [
            'direction' => ['required', 'in:credit,debit'],
            'units' => ['required_without:amount_inr', 'prohibits:amount_inr', 'numeric', 'integer', 'min:1', 'max:'.self::MAX_UNITS],
            'amount_inr' => ['required_without:units', 'prohibits:units', 'string', 'regex:/^(0|[1-9]\d{0,9})(\.\d{1,2})?$/D'],
            'idempotency_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'units.required_without' => 'Enter an amount.',
            'units.prohibits' => 'Send either units or a rupee amount, not both.',
            'amount_inr.required_without' => 'Enter an amount.',
            'amount_inr.prohibits' => 'Send either units or a rupee amount, not both.',
            'amount_inr.string' => 'Enter the rupee amount as text, for example 100.50.',
            'amount_inr.regex' => 'Enter a rupee amount with at most 2 decimal places, without signs or commas.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->filled('amount_inr')) {
                return;
            }

            $wallet = $this->route('wallet');
            if (! $wallet instanceof WalletAccount || $wallet->unit_code !== 'INR_PAISE') {
                $validator->errors()->add('amount_inr', 'Rupee amounts apply only to INR wallets.');

                return;
            }

            if ($validator->errors()->has('amount_inr')) {
                return;
            }

            $paise = $this->paise($this->string('amount_inr')->toString());
            if ($paise < 1 || $paise > self::MAX_UNITS) {
                $validator->errors()->add('amount_inr', 'Enter an amount of at least ₹0.01 and within the wallet limit.');
            }
        });
    }

    /** Ledger units for this adjustment: integer paise when a rupee amount was sent. */
    public function units(): int
    {
        return $this->filled('units')
            ? $this->integer('units')
            : $this->paise($this->string('amount_inr')->toString());
    }

    private function paise(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
