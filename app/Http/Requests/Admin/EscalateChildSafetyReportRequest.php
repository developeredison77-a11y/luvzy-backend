<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UserReport;
use Illuminate\Foundation\Http\FormRequest;

/** Records what was done with a child safety report outside LUVZY. */
final class EscalateChildSafetyReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission(UserReport::CHILD_SAFETY_PERMISSION) ?? false;
    }

    public function rules(): array
    {
        return [
            'escalation_status' => ['required', 'in:'.implode(',', UserReport::ESCALATION_STATUSES)],
            'authority_reference' => ['nullable', 'string', 'max:255'],
        ];
    }
}
