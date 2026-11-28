<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Safety;

use Illuminate\Foundation\Http\FormRequest;

final class StoreUserReportRequest extends FormRequest
{
    /** Categories the admin reports workflow stores and displays (matches its seeded reports) plus `other`. */
    public const CATEGORIES = ['spam', 'harassment', 'impersonation', 'inappropriate_content', 'other'];

    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'user_id' => [
                'required', 'integer', 'exists:users,id',
                fn (string $attribute, mixed $value, \Closure $fail) => (int) $value === (int) $this->user()?->getKey()
                    ? $fail(__('validation.safety.report_self'))
                    : null,
            ],
            'category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'details' => ['nullable', 'string', 'max:1000'],
            'block' => ['sometimes', 'boolean'],
        ];
    }
}
