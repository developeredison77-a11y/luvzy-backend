<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use App\Models\CallSession;
use App\Services\Calls\CallException;
use App\Services\Calls\CallRatingService;
use Illuminate\Foundation\Http\FormRequest;

final class RateCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Participant checks run before validation so a stranger gets the same 404 whatever they send.
        $call = $this->route('call');
        if ($this->user() !== null && $call instanceof CallSession && ! $call->isParticipant($this->user())) {
            throw CallException::notFound();
        }

        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'stars' => ['required', 'integer', 'between:1,5'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:'.CallRatingService::COMMENT_MAX],
        ];
    }
}
