<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Account;

use App\Http\Requests\Api\Concerns\ValidatesIndianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

final class RequestDeletionOtpRequest extends FormRequest
{
    use ValidatesIndianPhoneNumber;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['phone' => $this->indianPhoneNumberRules()];
    }
}
