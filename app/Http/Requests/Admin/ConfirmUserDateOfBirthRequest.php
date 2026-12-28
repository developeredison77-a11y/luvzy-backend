<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** An administrator confirms the date of birth saved for a member, with a recorded reason. */
final class ConfirmUserDateOfBirthRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = $this->user('admin');

        return ($admin?->hasPermission('users.update') ?? false) && $admin->hasPermission('users.profile.view');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            // The date the admin saw.
            'date_of_birth' => ['present', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
