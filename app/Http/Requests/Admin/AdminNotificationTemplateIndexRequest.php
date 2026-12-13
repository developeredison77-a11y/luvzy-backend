<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class AdminNotificationTemplateIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('notifications.templates.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:title,created_at,updated_at'],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            'per_page' => ['sometimes', 'nullable', 'in:10,25,50,100'],
            'kind' => ['sometimes', 'nullable', 'in:campaign,automatic'],
            'category' => ['sometimes', 'nullable', 'in:requested,engagement,calling,coins,host,retention,system,custom'],
            'purpose' => ['sometimes', 'nullable', 'in:promotional,transactional'],
            'enabled' => ['sometimes', 'nullable', 'in:0,1'],
        ];
    }

    public function after(): array
    {
        return [static function (Validator $validator): void {
            $from = $validator->getData()['from'] ?? now()->subDays(13)->toDateString();
            $to = $validator->getData()['to'] ?? now()->toDateString();

            if (strtotime($to) - strtotime($from) > 366 * 86400) {
                $validator->errors()->add('from', 'The selected reporting period cannot exceed 366 days.');
            }
        }];
    }

    public function filters(): array
    {
        return array_filter($this->validated(), static fn ($value): bool => $value !== null && $value !== '');
    }
}
