<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One request for every referral action: approve, void, resolve a case, mark reviewed, add a note, switch a code. */
final class AdminReferralActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('referrals.manage') ?? false;
    }

    public function rules(): array
    {
        if ($this->routeIs('admin.referrals.review')) {
            return ['note' => ['nullable', 'string', 'max:1000']];
        }
        if ($this->routeIs('admin.referrals.codes.active')) {
            return [
                'active' => ['required', 'boolean'],
                'note' => [Rule::requiredIf(! $this->boolean('active')), 'nullable', 'string', 'min:3', 'max:1000'],
            ];
        }

        return ['note' => ['required', 'string', 'min:3', 'max:1000']];
    }

    public function note(): ?string
    {
        $note = trim((string) $this->input('note', ''));

        return $note === '' ? null : $note;
    }
}
