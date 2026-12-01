<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

final class AdminWalletIndexRequest extends FormRequest
{
    private const MAX_RANGE_DAYS = 366;

    private const MIN_DATE = '2020-01-01';

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('wallets.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'asset_type' => ['sometimes', 'nullable', 'in:coins,earnings'],
            'ledger_direction' => ['sometimes', 'nullable', 'in:credit,debit'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.self::MIN_DATE, 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.self::MIN_DATE, 'before_or_equal:today', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:balance_units,asset_type,created_at'],
            'ledger_sort' => ['sometimes', 'nullable', 'in:created_at,direction,units'],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            'per_page' => ['sometimes', 'nullable', 'in:10,25,50,100'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Garbage dates already failed their own rules; never parse them again (that would be a 500).
            if ($validator->errors()->hasAny(['from', 'to'])) {
                return;
            }
            // The same effective bounds Admin\WalletController applies when one side is missing.
            $to = Carbon::createFromFormat('!Y-m-d', (string) ($this->input('to') ?: now()->toDateString()));
            $from = Carbon::createFromFormat('!Y-m-d', (string) ($this->input('from') ?: now()->subDays(13)->toDateString()));
            if ($from === false || $to === false) {
                return;
            }
            if (abs((int) $from->diffInDays($to)) > self::MAX_RANGE_DAYS) {
                $validator->errors()->add($this->filled('to') ? 'to' : 'from', 'The date range cannot exceed 366 days.');
            }
        });
    }

    public function filters(): array
    {
        return array_filter($this->validated(), static fn ($value): bool => $value !== null && $value !== '');
    }
}
