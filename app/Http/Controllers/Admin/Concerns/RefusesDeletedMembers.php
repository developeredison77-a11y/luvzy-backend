<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/** A deleted account is a tombstone: admin write paths refuse it. */
trait RefusesDeletedMembers
{
    private function refuseDeleted(?User $user): void
    {
        if ($user?->isDeleted()) {
            throw ValidationException::withMessages(['status' => 'This account was deleted and cannot be changed.']);
        }
    }
}
