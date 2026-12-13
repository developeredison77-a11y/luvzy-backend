<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads database session rows. Member and admin sessions share the `sessions` table and the numeric `user_id` column
 * (admin id 5 and member id 5 both write user_id = 5), so only the payload's web-guard login key says that a row
 * is a member's login. The payload is base64 (and optionally encrypted) text, so this cannot be done in SQL.
 */
final class MemberSessionPayload
{
    /** The member id a session payload logged in through the web guard, or null (admin guard, guest, unreadable payload). */
    public static function memberId(string $payload, ?string $key = null): ?int
    {
        $key ??= Auth::guard('web')->getName();

        try {
            $data = base64_decode($payload, true);
            if ($data === false) {
                return null;
            }
            // Mirrors EncryptedStore::prepareForUnserialize: the encrypter (serialize=true) unserializes once, the
            // session serialization format then decodes the attributes.
            if (config('session.encrypt')) {
                $data = Crypt::decrypt($data);
            }
            $attributes = config('session.serialization') === 'json'
                ? json_decode((string) $data, true)
                : @unserialize((string) $data, ['allowed_classes' => false]);
        } catch (Throwable) {
            return null;
        }

        $id = is_array($attributes) ? ($attributes[$key] ?? null) : null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    /**
     * Ids of members with a web-guard session row active since the timestamp. A row only counts when its payload logs
     * that same member in through the web guard, never because an admin session happens to share the numeric id.
     *
     * @return list<int>
     */
    public static function liveMemberIds(int $activeSince): array
    {
        $key = Auth::guard('web')->getName();
        $ids = [];
        foreach (DB::table((string) config('session.table', 'sessions'))
            ->whereNotNull('user_id')
            ->where('last_activity', '>=', $activeSince)
            ->get(['user_id', 'payload']) as $row) {
            $memberId = self::memberId((string) $row->payload, $key);
            if ($memberId !== null && $memberId === (int) $row->user_id) {
                $ids[$memberId] = true;
            }
        }

        return array_keys($ids);
    }
}
