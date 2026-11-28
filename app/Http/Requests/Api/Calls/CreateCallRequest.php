<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

final class CreateCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:audio,video'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'callee_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'profile_key' => ['sometimes', 'nullable', 'string', 'max:512'],
            'random' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $random = $this->boolean('random');
            $hasId = $this->filled('callee_id');
            $hasKey = $this->filled('profile_key');

            // A random call may carry the profile_key the client matched (from random-call-profiles), never a raw callee_id.
            if ($random && $hasId) {
                $validator->errors()->add('random', __('validation.calls.random_with_callee'));
            } elseif (! $random && ! $hasId && ! $hasKey) {
                $validator->errors()->add('callee_id', __('validation.calls.host_required'));
            } elseif ($hasId && $hasKey) {
                $validator->errors()->add('profile_key', __('validation.calls.callee_or_profile'));
            }
        });
    }
}
