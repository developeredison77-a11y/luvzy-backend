<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Move a host to another plan (e.g. on her contact request), with a recorded reason. */
final class UpdateUserHostPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('users.update') ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return ['plan_id.required' => 'Choose a plan.'];
    }
}
