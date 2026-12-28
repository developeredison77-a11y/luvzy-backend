<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Profile;

use App\Http\Requests\Api\Concerns\ValidatesAdultBirthDate;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

final class StoreDateOfBirthRequest extends FormRequest
{
    use ValidatesAdultBirthDate;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['date_of_birth' => $this->adultBirthDateRules()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->adultBirthDateMessages();
    }

    protected function failedValidation(Validator $validator): void
    {
        // The fact only, never the date: an under-18 answer is not stored on the account.
        $failed = $validator->failed()['date_of_birth'] ?? [];
        // Only a real past date that shows under 18: not text that is no date, and not a future date.
        if (isset($failed['BeforeOrEqual']) && ! isset($failed['Date'])
            && Carbon::parse((string) $this->input('date_of_birth'), 'Asia/Kolkata')->lt(now('Asia/Kolkata')->startOfDay())) {
            // Warning, because production drops anything lower.
            Log::warning('under_18_date_submitted', ['user_id' => $this->user()?->getKey(), 'at' => now()->toIso8601String()]);
        }

        parent::failedValidation($validator);
    }
}
