<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use Illuminate\Foundation\Http\FormRequest;

final class RandomMatchRequest extends FormRequest
{
    /** Profile keys are URL-safe base64 (see HomeController::profileKey()). */
    private const KEY_RULES = ['string', 'max:512', 'regex:/\A[A-Za-z0-9_-]+\z/'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:audio,video'],
            'exclude' => ['sometimes', 'array', 'max:50'],
            'exclude.*' => self::KEY_RULES,
            // Confirm mode needs the server-issued token; a bare profile key would let any key holder probe a host's busy state.
            'profile_key' => ['prohibited'],
            'match_token' => ['sometimes', 'nullable', 'string', 'max:1024', 'regex:/\A[A-Za-z0-9+\/=_-]+\z/'],
        ];
    }
}
