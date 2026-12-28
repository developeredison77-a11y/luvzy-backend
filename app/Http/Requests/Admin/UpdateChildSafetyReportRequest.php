<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UserReport;
use Illuminate\Foundation\Http\FormRequest;

/** A review decision in the restricted queue: the same input as ordinary reports, under the child safety permission. */
final class UpdateChildSafetyReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission(UserReport::CHILD_SAFETY_PERMISSION) ?? false;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:open,under_review,resolved,dismissed'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
