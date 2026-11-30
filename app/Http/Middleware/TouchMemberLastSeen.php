<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Records `users.last_seen_at` on member API activity, at most once per minute (no query while it is fresh). */
final class TouchMemberLastSeen
{
    public const INTERVAL_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User) {
            $last = $user->last_seen_at;
            if ($last === null || $last->diffInSeconds(now(), true) >= self::INTERVAL_SECONDS) {
                // A host who switched her availability off is not tracked, so going offline really hides her activity.
                $user->loadMissing('profile');
                if ($user->profile?->account_type === 'girl' && $user->presence_status !== 'online') {
                    return $next($request);
                }

                $now = now();
                // Query builder on purpose: no updated_at bump and no model events for a presence heartbeat.
                DB::table('users')->where('id', $user->getKey())->update(['last_seen_at' => $now]);
                $user->setAttribute('last_seen_at', $now);
                $user->syncOriginalAttribute('last_seen_at');
            }
        }

        return $next($request);
    }
}
