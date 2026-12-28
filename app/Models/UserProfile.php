<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\UserProfileAdminSyncObserver;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy(UserProfileAdminSyncObserver::class)]
final class UserProfile extends Model
{
    /** City saved for a member who has none (nothing detected or given), so they can still be listed and use Spotlight. */
    public const DEFAULT_CITY = 'Kochi';

    /** Who vouched for the birth date (`date_of_birth_confirmation_source`). */
    public const DOB_SOURCE_MEMBER = 'member';

    public const DOB_SOURCE_REGISTRATION = 'registration';

    public const DOB_SOURCE_BACKFILL = 'backfill';

    public const DOB_SOURCE_ADMIN = 'admin';

    /** Changed by an admin and not yet confirmed: the member cannot override it. */
    public const DOB_SOURCE_ADMIN_EDIT = 'admin_edit';

    /** Set by the two methods below, so the saving hook keeps the confirmation they wrote. */
    private bool $birthDateStatusStated = false;

    protected $fillable = ['user_id', 'account_type', 'date_of_birth', 'city', 'occupation', 'bio', 'interests', 'notifications_enabled', 'offline_alerts_enabled', 'signup_latitude', 'signup_longitude', 'signup_location_accuracy_m'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'date_of_birth_confirmed_at' => 'datetime', 'interests' => 'array', 'notifications_enabled' => 'boolean', 'offline_alerts_enabled' => 'boolean', 'signup_latitude' => 'encrypted', 'signup_longitude' => 'encrypted', 'signup_location_accuracy_m' => 'encrypted'];
    }

    protected static function booted(): void
    {
        // A change of the birth date is unconfirmed unless the writer says who vouched for it; clearing it removes
        // everything.
        self::saving(static function (self $profile): void {
            if ($profile->isDirty('date_of_birth') && (! $profile->birthDateStatusStated || $profile->date_of_birth === null)) {
                $profile->forceFill(['date_of_birth_confirmed_at' => null, 'date_of_birth_confirmed_by' => null, 'date_of_birth_confirmation_source' => null]);
            }
            $profile->birthDateStatusStated = false;
        });
    }

    /** Marks the birth date being saved (or already saved) as confirmed. The caller saves. */
    public function confirmBirthDate(string $source, ?int $adminId = null): self
    {
        $this->birthDateStatusStated = true;

        return $this->forceFill(['date_of_birth_confirmed_at' => now(), 'date_of_birth_confirmed_by' => $adminId, 'date_of_birth_confirmation_source' => $source]);
    }

    /** An admin changed the date: unconfirmed until an admin confirms it. The caller saves. */
    public function holdBirthDateForReview(): self
    {
        $this->birthDateStatusStated = true;

        return $this->forceFill(['date_of_birth_confirmed_at' => null, 'date_of_birth_confirmed_by' => null, 'date_of_birth_confirmation_source' => self::DOB_SOURCE_ADMIN_EDIT]);
    }

    /** True when the date was set or confirmed by an admin, so the member cannot change it. */
    public function birthDateIsAdminSet(): bool
    {
        return in_array($this->date_of_birth_confirmation_source, [self::DOB_SOURCE_ADMIN, self::DOB_SOURCE_ADMIN_EDIT], true);
    }

    /** No birth date, or one the member never gave (the old sign-up placeholder): the member has to be asked. */
    public function needsBirthDate(): bool
    {
        return $this->date_of_birth === null || $this->date_of_birth_confirmed_at === null;
    }

    /**
     * Latest birth date that is 18 today in India time, the same date sign-up validation uses (ValidatesAdultBirthDate),
     * not the UTC date: a member who signs up between 00:00 and 05:30 IST with the earliest allowed birth date must not
     * be hidden until 05:30.
     */
    public static function adultCutoff(): string
    {
        return now('Asia/Kolkata')->startOfDay()->subYearsNoOverflow(18)->toDateString();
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
     * The site's age rule as a query condition: a confirmed birth date showing 18 or older. A missing or unconfirmed
     * birth date is excluded.
     */
    public static function whereAgeAllowed(QueryBuilder $query, string $column = 'date_of_birth'): QueryBuilder
    {
        $cutoff = self::adultCutoff();

        return $query->where(fn ($age) => $age->whereNotNull($column.'_confirmed_at')->whereNotNull($column)->whereDate($column, '<=', $cutoff));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
