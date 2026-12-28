<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UserReport;
use Illuminate\Foundation\Http\FormRequest;

/** Keeps (or releases) the evidence of a child safety report. */
final class ChildSafetyLegalHoldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission(UserReport::CHILD_SAFETY_PERMISSION) ?? false;
    }

    public function rules(): array
    {
        return [
            'legal_hold' => ['required', 'boolean'],
        ];
    }
}
