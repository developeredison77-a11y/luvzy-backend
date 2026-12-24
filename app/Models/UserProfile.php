<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\UserProfileAdminSyncObserver;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

#[ObservedBy(UserProfileAdminSyncObserver::class)]
final class UserProfile extends Model
{
    /** City saved for a member who has none (nothing detected or given), so they can still be listed and use Spotlight. */
    public const DEFAULT_CITY = 'Kochi';

    protected $fillable = ['user_id', 'account_type', 'date_of_birth', 'city', 'occupation', 'bio', 'interests', 'notifications_enabled', 'offline_alerts_enabled', 'signup_latitude', 'signup_longitude', 'signup_location_accuracy_m'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'interests' => 'array', 'notifications_enabled' => 'boolean', 'offline_alerts_enabled' => 'boolean', 'signup_latitude' => 'encrypted', 'signup_longitude' => 'encrypted', 'signup_location_accuracy_m' => 'encrypted'];
    }

    /** Trims Unicode whitespace; null when nothing is left. */
    public static function normalizeCity(?string $city): ?string
    {
        if ($city === null) {
            return null;
        }
        $trimmed = preg_replace('/^[\s\p{Z}\p{Cc}]+|[\s\p{Z}\p{Cc}]+$/u', '', $city);

        return $trimmed === null || $trimmed === '' ? null : $trimmed;
    }

    /**
     * Birth date saved for a new phone sign-up (which does not ask for one; the member confirms 18+ instead):
     * 1 January of the year 18 years before the sign-up date, e.g. a sign-up on 21 Nov 2026 gets 2008-01-01.
     * That is always at least 18 years ago. The member can change it in Edit profile.
     */
    public static function defaultSignupBirthDate(?\DateTimeInterface $signedUpAt = null): string
    {
        return Carbon::instance($signedUpAt ?? now())->subYears(18)->startOfYear()->toDateString();
    }

    /**
     * The site's age rule as a query condition. Every member confirms they are 18 or older when they register,
     * so no saved birth date is fine; only a saved birth date showing under 18 is excluded.
     */
    public static function whereAgeAllowed(QueryBuilder $query, string $column = 'date_of_birth'): QueryBuilder
    {
        // The cutoff is today in India time, the same date sign-up validation uses (ValidatesAdultBirthDate), not the UTC date:
        // a member who signs up between 00:00 and 05:30 IST with the earliest allowed birth date must not be hidden until 05:30.
        $cutoff = now('Asia/Kolkata')->startOfDay()->subYearsNoOverflow(18)->toDateString();

        return $query->where(fn ($age) => $age->whereNull($column)->orWhereDate($column, '<=', $cutoff));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
