<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Admin\UserDisplayOrderService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateUserRequest extends FormRequest
{
    /** Fields whose `expected[...]` value the form may send. */
    public const EXPECTED_FIELDS = [
        'name', 'phone_number', 'host_call_plan_id', 'video_call_enabled', 'audio_call_enabled', 'chat_enabled',
        'is_paid_host', 'account_type', 'date_of_birth', 'city', 'occupation', 'bio', 'display_position',
    ];

    public function authorize(): bool
    {
        $admin = $this->user('admin');

        return $admin?->hasPermission('users.update') === true
            && $admin->hasPermission('users.profile.view')
            && (! $this->exists('phone_number') || $admin->hasPermission('users.contact.view'));
    }

    /** Multipart forms send an omitted switch as an empty value (null after ConvertEmptyStringsToNull): treat it as not sent. */
    protected function prepareForValidation(): void
    {
        foreach (['video_call_enabled', 'audio_call_enabled', 'chat_enabled'] as $flag) {
            if ($this->exists($flag) && ($this->input($flag) === null || $this->input($flag) === '')) {
                $this->request->remove($flag);
                if ($this->isJson()) {
                    $this->json()->remove($flag);
                }
            }
        }
    }

    public function rules(): array
    {
        return [
            // Every member field is optional: the form sends only what the admin changed, so unsent fields keep the member's current values.
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone_number' => ['sometimes', 'nullable', 'string', 'regex:/^\\+91[6-9]\\d{9}$/', Rule::unique('users', 'phone_number')->ignore($this->route('user')?->id)],
            'host_call_plan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('host_call_plans', 'id')->whereNull('deleted_at')],
            // Optional: the form sends a switch only when the admin changed it, so a stale form never overwrites the member's own choice.
            'video_call_enabled' => ['sometimes', 'boolean'],
            'audio_call_enabled' => ['sometimes', 'boolean'],
            'chat_enabled' => ['sometimes', 'boolean'],
            'is_paid_host' => ['sometimes', 'boolean'],
            'account_type' => ['sometimes', 'nullable', 'string', 'max:24'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'occupation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            // Listing position in the website listings (lower first); each position belongs to one member.
            'display_position' => [
                'bail', 'sometimes', 'nullable', 'integer', 'min:1', 'max:'.UserDisplayOrderService::MAX_POSITION,
                function (string $attribute, mixed $value, Closure $fail): void {
                    $holder = app(UserDisplayOrderService::class)->holderOf((int) $value, $this->route('user')?->getKey());
                    if ($holder !== null) {
                        $fail(UserDisplayOrderService::takenMessage((int) $value, $holder));
                    }
                },
            ],
            'profile_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=4096,max_height=4096'],
            'reason' => ['required', 'string', 'max:1000'],
            // The value each sent field had when the form loaded; a mismatch means the member changed meanwhile (stale save).
            'expected' => [
                'sometimes', 'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_array($value) && array_diff(array_keys($value), self::EXPECTED_FIELDS) !== []) {
                        $fail('The expected values contain a field that cannot be edited.');
                    }
                },
            ],
            'expected.*' => [
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value !== null && ! is_scalar($value)) {
                        $fail('The expected value must be a plain value.');
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $range = 'Enter a listing position from 1 to '.number_format(UserDisplayOrderService::MAX_POSITION).'.';

        return [
            'display_position.integer' => 'The listing position must be a whole number, like 5.',
            'display_position.min' => $range,
            'display_position.max' => $range,
        ];
    }
}
