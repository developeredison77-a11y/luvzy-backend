<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

final class AdminUserIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('users.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:active,suspended,deleted'],
            'account_type' => ['sometimes', 'nullable', 'in:boy,girl'],
            'presence' => ['sometimes', 'nullable', 'in:online,offline'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:created_at,name,status,order_number,rating'],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            'per_page' => ['sometimes', 'nullable', 'in:10,25,50,100'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $from = $this->input('from');
            $to = $this->input('to');
            if ($validator->errors()->isNotEmpty() || ! is_string($from) || ! is_string($to)) {
                return;
            }

            if (Carbon::createFromFormat('!Y-m-d', $from)->diffInDays(Carbon::createFromFormat('!Y-m-d', $to)) > 366) {
                $validator->errors()->add('to', 'The selected date range may not exceed 366 days.');
            }
        }];
    }

    public function filters(): array
    {
        return array_filter($this->validated(), static fn ($value): bool => $value !== null && $value !== '');
    }
}
