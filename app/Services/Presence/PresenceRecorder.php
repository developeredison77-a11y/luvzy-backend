<?php

declare(strict_types=1);

namespace App\Services\Presence;

use App\Events\AdminUsersUpdated;
use App\Events\MemberPresenceChanged;
use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of `users.presence_status`. A change is a compare-and-set UPDATE (it only succeeds while the stored
 * value is still the one this call saw and differs from the new one), so two writers racing cannot both record the
 * same change. Each real change adds one `member_presence_changes` row, dispatches {@see MemberPresenceChanged} after
 * commit and tells open admin member pages. A write to the status the member already has changes nothing.
 *
 * It uses the query builder, so no model events fire: the admin refresh hint is sent here, and the in-memory user is
 * synced so `wasChanged('presence_status')` still works for middleware that reads it.
 */
final class PresenceRecorder
{
    /** @return bool true when the status changed */
    public function change(User $user, string $to, string $source, ?AdminUser $admin = null): bool
    {
        $from = $user->presence_status;

        return DB::transaction(function () use ($user, $to, $source, $admin, $from): bool {
            // The in-memory value is usually current, so the common case is one UPDATE. When it is stale the
            // compare fails and the stored value is read once.
            for ($attempt = 0; $attempt < 2; $attempt++) {
                if ($from === $to) {
                    return false;
                }
                $updated = User::query()->whereKey($user->getKey())
                    ->when($from === null, fn ($query) => $query->whereNull('presence_status'), fn ($query) => $query->where('presence_status', $from))
                    ->update(['presence_status' => $to]);
                if ($updated === 1) {
                    break;
                }
                $from = User::query()->whereKey($user->getKey())->value('presence_status');
            }
            if ($updated !== 1) {
                return false;
            }

            DB::table('member_presence_changes')->insert([
                'user_id' => $user->getKey(),
                'from_status' => $from,
                'to_status' => $to,
                'source' => $source,
                'admin_user_id' => $admin?->getKey(),
                'created_at' => now(),
            ]);

            $user->setAttribute('presence_status', $to);
            $user->syncChanges();
            $user->syncOriginalAttribute('presence_status');

            AdminUsersUpdated::dispatch([$user->getKey()], ['presence_status']);
            MemberPresenceChanged::dispatch((int) $user->getKey(), $from, $to, $source);

            return true;
        });
    }
}
