<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class AdminGiftIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('gifts.view') ?? false;
    }

    public function rules(): array
    {
        return [
            // Dates are Asia/Kolkata calendar days.
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sender' => ['sometimes', 'nullable', 'string', 'max:100'],
            'recipient' => ['sometimes', 'nullable', 'string', 'max:100'],
            'min_coins' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'source' => ['sometimes', 'nullable', 'in:direct,request'],
            'per_page' => ['sometimes', 'nullable', 'in:10,25,50,100'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $from = $this->input('from');
            $to = $this->input('to');
            if ($validator->errors()->isNotEmpty() || ! is_string($from) || ! is_string($to) || $from === '' || $to === '') {
                return;
            }

            if (Carbon::createFromFormat('!Y-m-d', $from)->diffInDays(Carbon::createFromFormat('!Y-m-d', $to)) > 366) {
                $validator->errors()->add('to', 'The date range cannot exceed 366 days.');
            }
        }];
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return array_filter(
            $this->safe()->only(['from', 'to', 'sender', 'recipient', 'min_coins', 'source', 'per_page']),
            static fn ($value): bool => $value !== null && $value !== '',
        );
    }
}
