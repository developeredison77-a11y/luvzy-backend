<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class AdminAuditIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('audit_logs.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'action' => ['sometimes', 'nullable', 'string', 'max:100'],
            'result' => ['sometimes', 'nullable', 'in:succeeded,failed,denied'],
            'actor_id' => ['sometimes', 'nullable', 'integer', 'exists:admin_users,id'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:created_at,action,result'],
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
