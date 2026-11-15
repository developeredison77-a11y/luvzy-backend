<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\App\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class LoginCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }
}
