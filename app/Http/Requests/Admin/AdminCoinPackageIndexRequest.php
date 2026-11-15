<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

final class AdminCoinPackageIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_packages.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:available,scheduled,expired,disabled'],
            'sort' => ['sometimes', 'nullable', 'in:name,price_minor,coin_amount,display_order,created_at'],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            'per_page' => ['sometimes', 'nullable', 'in:10,25,50,100'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $from = $this->input('from');
            $to = $this->input('to');
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (is_string($from) !== is_string($to)) {
                $validator->errors()->add(is_string($from) ? 'to' : 'from', 'Both reporting dates must be provided together.');

                return;
            }

            if (! is_string($from) || ! is_string($to)) {
                return;
            }

            $fromDate = Carbon::createFromFormat('!Y-m-d', $from);
            $toDate = Carbon::createFromFormat('!Y-m-d', $to);
            if ($toDate->lt($fromDate)) {
                $validator->errors()->add('to', 'The end date must be on or after the start date.');

                return;
            }

            if ($fromDate->diffInDays($toDate) > 366) {
                $validator->errors()->add('to', 'The selected date range may not exceed 366 days.');
            }
        }];
    }

    public function filters(): array
    {
        return array_filter($this->validated(), static fn ($value): bool => $value !== null && $value !== '');
    }
}
