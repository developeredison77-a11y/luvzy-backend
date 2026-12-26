<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class AdminReferralIndexRequest extends FormRequest
{
    public const SORTS = ['created_at', 'qualified_at', 'qualifying_minor', 'status', 'risk_level'];

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('referrals.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', 'in:pending,qualified'],
            'reward_status' => ['sometimes', 'nullable', 'in:none,credited,pending_review,voided,reversed'],
            'open_case' => ['sometimes', 'nullable', 'boolean'],
            'suspicious' => ['sometimes', 'nullable', 'boolean'],
            'play_qualified' => ['sometimes', 'nullable', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:'.implode(',', self::SORTS)],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'in:20,50'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /** @return array<string, mixed> Validated filters without empty values. */
    public function filters(): array
    {
        return array_filter($this->validated(), static fn ($value): bool => $value !== null && $value !== '');
    }
}
