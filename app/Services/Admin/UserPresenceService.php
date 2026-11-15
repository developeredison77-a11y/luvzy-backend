<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserPresenceService
{
    public function update(Request $request, AdminUser $actor, User $user, string $presence, string $reason): User
    {
        return DB::transaction(function () use ($request, $actor, $user, $presence, $reason): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $before = $locked->presence_status;

            if ($before === $presence) {
                throw ValidationException::withMessages(['presence' => 'The user already has this manual presence status.']);
            }

            $locked->forceFill(['presence_status' => $presence])->save();

            app(AdminAuditService::class)->record(
                $request,
                'users.presence_changed',
                'succeeded',
                $actor,
                User::class,
                $locked->getKey(),
                $reason,
                ['presence_status' => $before],
                ['presence_status' => $presence],
            );

            return $locked;
        });
    }
}
