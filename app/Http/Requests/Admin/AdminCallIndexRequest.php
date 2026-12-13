<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class AdminCallIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('calls.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:ringing,ongoing,ended,rejected,missed,cancelled,failed'],
            'type' => ['sometimes', 'nullable', 'in:audio,video'],
            'mode' => ['sometimes', 'nullable', 'in:direct,random'],
            // rated = any star rating, skipped = the caller skipped the prompt, unrated = neither, 1-5 = that many stars.
            'rating' => ['sometimes', 'nullable', 'in:rated,skipped,unrated,1,2,3,4,5'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:created_at,billed_minutes,coins_charged,status'],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            'per_page' => ['sometimes', 'nullable', 'in:10,25,50,100'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->filled('from') && $this->filled('to') && $this->date('from')?->diffInDays($this->date('to')) > 366) {
                $validator->errors()->add('to', 'The date range cannot exceed 366 days.');
            }
        });
    }

    public function filters(): array
    {
        return array_filter($this->validated(), static fn ($value): bool => $value !== null && $value !== '');
    }
}
