<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\App;

use Illuminate\Foundation\Http\FormRequest;

final class StorePushDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fid' => ['required', 'string', 'min:8', 'max:255', 'regex:/^[A-Za-z0-9_:.\-]+$/'],
            'platform' => ['required', 'string', 'in:android'],
            'app_version' => ['nullable', 'string', 'max:32'],
            // The OS notification permission the app reported. Lets the admin stats tell "denied" apart from "push failed".
            'notifications_permission' => ['nullable', 'string', 'in:granted,denied,unknown'],
            // Reported by newer app builds: whether the incoming-call notification channel is on, and whether the lock-screen call screen is allowed.
            'incoming_call_channel' => ['nullable', 'string', 'in:enabled,blocked,unknown'],
            'full_screen_intent' => ['nullable', 'string', 'in:granted,denied,unknown'],
        ];
    }
}
