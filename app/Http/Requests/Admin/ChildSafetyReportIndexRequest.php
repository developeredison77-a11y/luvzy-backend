<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UserReport;
use Illuminate\Foundation\Http\FormRequest;

/** Filters of the restricted child safety queue. */
final class ChildSafetyReportIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission(UserReport::CHILD_SAFETY_PERMISSION) ?? false;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', 'in:open,under_review,resolved,dismissed'],
        ];
    }
}
