<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Observers\UserAdminSyncObserver;
use App\Services\Account\AccountErasureService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use LogicException;

#[ObservedBy(UserAdminSyncObserver::class)]
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** A deleted account: the row stays as a tombstone for history and accounting, and can never come back. */
    public const STATUS_DELETED = 'deleted';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'email', 'password'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'profile_image_path',
        'pending_profile_image_path',
        'profile_image_moderation_reason',
        'profile_image_reviewed_by',
        'phone_number',
        'phone_verified_at',
    ];

    /** Lower-case letters and digits without look-alikes (no 0/o, 1/l/i). */
    private const PUBLIC_ID_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const PUBLIC_ID_LENGTH = 8;

    /** A new random public code that no member has yet. */
    public static function newPublicId(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::PUBLIC_ID_LENGTH; $i++) {
                $code .= self::PUBLIC_ID_ALPHABET[random_int(0, strlen(self::PUBLIC_ID_ALPHABET) - 1)];
            }
        } while (DB::table('users')->where('public_id', $code)->exists());

        return $code;
    }

    /**
     * The member a website link points at: a handle ("meera-nair-k7x9q2mb"), a bare public code, or — for older
     * links and the mobile app — a numeric id. Only the code after the last "-" is used, so renamed members'
     * old links keep working.
     */
    public static function findByHandle(string|int $reference): ?self
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return null;
        }
        if (ctype_digit($reference)) {
            return self::query()->find((int) $reference);
        }
        $code = strtolower((string) last(explode('-', $reference)));
        if (preg_match('/\A['.self::PUBLIC_ID_ALPHABET.']{'.self::PUBLIC_ID_LENGTH.'}\z/', $code) !== 1) {
            return null;
        }

        return self::query()->where('public_id', $code)->first();
    }

    /** The member's URL handle: name slug + public code (just the code if the name has no usable letters). */
    /** The site's age rule: a confirmed birth date showing 18 or older. Query form: UserProfile::whereAgeAllowed(). */
    public function meetsAgeRule(): bool
    {
        return $this->ageCheck() === null;
    }

    /** `required`: no confirmed birth date yet. `restricted`: confirmed and under 18. Null: allowed. */
    public function ageCheck(): ?string
    {
        $profile = $this->profile;
        if ($profile === null || $profile->needsBirthDate()) {
            return 'required';
        }

        return $profile->date_of_birth->toDateString() > UserProfile::adultCutoff() ? 'restricted' : null;
    }

    /**
     * Age shown to other members: girls' age from their birth date; boys' age is never shown (null), so every
     * member-facing payload (website and app) leaves it out. Admin pages read the birth date directly.
     */
    public function displayAge(): ?int
    {
        $profile = $this->profile;

        return $profile?->account_type === 'boy' ? null : $profile?->date_of_birth?->age;
    }

    /**
     * Whether this member can take part in chat: active, verified, chat switched on and the age rule.
     * Lists use it to decide whether to offer "Message"; ChatMessagingService enforces it.
     */
    public function canChat(): bool
    {
        return $this->status === 'active' && $this->is_verified && $this->chat_enabled && $this->meetsAgeRule();
    }

    /**
     * Whether this member can open and read existing chats. A girl who turned chat off keeps read access to her past
     * conversations (nobody can send); boys still need chat switched on.
     */
    public function canReadChat(): bool
    {
        $this->loadMissing('profile');

        return $this->status === 'active' && $this->is_verified && $this->meetsAgeRule()
            && ($this->chat_enabled || strtolower(trim((string) $this->profile?->account_type)) === 'girl');
    }

    /**
     * Girls only: which of video calls, audio calls and chat she accepts. Null for boys (they do not choose).
     *
     * @return array{video_call_enabled: bool, audio_call_enabled: bool, chat_enabled: bool}|null
     */
    public function communicationSettings(): ?array
    {
        $this->loadMissing('profile');
        if ($this->profile?->account_type !== 'girl') {
            return null;
        }

        return [
            'video_call_enabled' => (bool) $this->video_call_enabled,
            'audio_call_enabled' => (bool) $this->audio_call_enabled,
            'chat_enabled' => (bool) $this->chat_enabled,
        ];
    }

    /**
     * A girl whose profile the LUVZY team has not verified yet. She may sign in but waits on the website's
     * /verification-pending page; member APIs answer 403 `verification_pending` (EnsureVerifiedMember). Boys are
     * verified at sign-up, so they never wait.
     */
    public function isAwaitingVerification(): bool
    {
        // An in-memory model may not carry the column; fall back to the stored value.
        $verified = array_key_exists('is_verified', $this->getAttributes())
            ? $this->is_verified
            : self::query()->whereKey($this->getKey())->value('is_verified');
        if ((bool) $verified) {
            return false;
        }

        return $this->isGirlAccount();
    }

    /**
     * True when an administrator removed this member's verification (boy or girl): she is not verified AND the admin
     * audit trail holds a `users.verification_changed` row for her. A girl who never was verified has no such row and
     * keeps the waiting page; a user whose flag was never set (boys at sign-up, factories) is not locked. The one
     * place that decides it, so a stored column can replace it later.
     */
    public function verificationRemovedByAdmin(): bool
    {
        $verified = array_key_exists('is_verified', $this->getAttributes())
            ? $this->is_verified
            : self::query()->whereKey($this->getKey())->value('is_verified');
        if ($verified === null || (bool) $verified) {
            return false;
        }

        return AdminAuditLog::query()
            ->where('action', 'users.verification_changed')
            ->where('subject_type', self::class)
            ->where('subject_id', (string) $this->getKey())
            ->exists();
    }

    /**
     * Query-level twin of verificationRemovedByAdmin(): keeps members whose flag is unset or true, and those with no
     * `users.verification_changed` audit row. Works on Eloquent and plain query builders (`$idColumn` is the users id column).
     *
     * @param  Builder<self>|\Illuminate\Database\Query\Builder  $query
     */
    public static function whereNotVerificationRemoved($query, string $idColumn = 'users.id', string $flagColumn = 'users.is_verified')
    {
        return $query->where(fn ($outer) => $outer
            ->whereNull($flagColumn)
            ->orWhere($flagColumn, true)
            ->orWhereNotExists(fn ($audit) => $audit->from('admin_audit_logs')
                ->where('admin_audit_logs.action', 'users.verification_changed')
                ->where('admin_audit_logs.subject_type', self::class)
                ->whereRaw('admin_audit_logs.subject_id = CAST('.$idColumn.' AS CHAR)')));
    }

    /** @param  Builder<self>  $query */
    public function scopeNotVerificationRemoved($query): void
    {
        self::whereNotVerificationRemoved($query);
    }

    /** A girl ("host") account: the one predicate for the verification gate and the Host Terms rule. */
    public function isGirlAccount(): bool
    {
        return mb_strtolower(trim((string) $this->profile?->account_type)) === 'girl';
    }

    /** `pending` while a girl waits for the team's verification (see isAwaitingVerification), else `verified`. */
    public function verificationStatus(): string
    {
        return $this->isAwaitingVerification() ? 'pending' : 'verified';
    }

    /** Null for a deleted member whose code was erased: she is never given a new one. */
    public function handle(): ?string
    {
        if (! array_key_exists('public_id', $this->getAttributes()) && $this->exists) {
            // Loaded with a column list that left the code out: read the stored one, never replace it.
            $this->setRawAttributes([...$this->getAttributes(), 'public_id' => DB::table('users')->where('id', $this->getKey())->value('public_id')], true);
        }
        if ($this->public_id === null) {
            // Rows written without the model (bulk inserts) get their code the first time a link is needed.
            // The status test is in the query: the model may be stale or loaded without the column.
            DB::table('users')->where('id', $this->getKey())->whereNull('public_id')->where('status', '!=', self::STATUS_DELETED)
                ->update(['public_id' => self::newPublicId()]);
            $this->setRawAttributes([...$this->getAttributes(), 'public_id' => DB::table('users')->where('id', $this->getKey())->value('public_id')], true);
            if ($this->public_id === null) {
                return null;
            }
        }
        $slug = Str::slug((string) $this->name);

        return $slug === '' ? $this->public_id : Str::limit($slug, 40, '').'-'.$this->public_id;
    }

    public function isDeleted(): bool
    {
        return $this->status === self::STATUS_DELETED;
    }

    protected static function booted(): void
    {
        static::updating(static function (User $user): void {
            if (! $user->isDirty(['status', 'phone_number', 'name', 'email', 'profile_image_path'])) {
                return;
            }
            // A model loaded without the status column reads the stored one.
            $status = array_key_exists('status', $user->getRawOriginal())
                ? $user->getRawOriginal('status')
                : DB::table('users')->where('id', $user->getKey())->value('status');
            if ($status !== self::STATUS_DELETED) {
                return;
            }
            // Only the values the erasure writes may land on a tombstone.
            $personal = ($user->isDirty('name') && $user->getAttributes()['name'] !== AccountErasureService::DELETED_NAME)
                || ($user->isDirty('email') && $user->getAttributes()['email'] !== null)
                || ($user->isDirty('profile_image_path') && $user->getAttributes()['profile_image_path'] !== null);
            if ($personal || $user->isDirty('status') || ($user->getAttributes()['phone_number'] ?? null) !== null) {
                throw new LogicException('A deleted account cannot be restored.');
            }
        });
        static::creating(static function (User $user): void {
            if (empty($user->public_id)) {
                $user->public_id = self::newPublicId();
            }
        });
        static::created(static function (User $user): void {
            if ((int) ($user->getAttributes()['order_number'] ?? 0) !== 0) {
                return;
            }

            // New members go to the end of the listings with a position nobody uses (admins can give members any free
            // position, so the id alone could already be taken).
            $highest = (int) DB::table('users')->where('id', '<>', $user->getKey())->max('order_number');
            $position = max((int) $user->getKey(), $highest + 1);
            DB::table('users')->where('id', $user->getKey())->update(['order_number' => $position]);
            $user->setAttribute('order_number', $position);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_number' => 'integer',
            'video_call_enabled' => 'boolean',
            'audio_call_enabled' => 'boolean',
            'chat_enabled' => 'boolean',
            'is_verified' => 'boolean',
            'explore_visible' => 'boolean',
            'is_paid_host' => 'boolean',
            'missed_call_streak_callers' => 'array',
            'last_seen_at' => 'datetime',
            'host_plan_selected_at' => 'datetime',
            'host_plan_wait_reset_at' => 'datetime',
            'earnings_held_at' => 'datetime',
            'coin_spending_paused_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'profile_image_submitted_at' => 'immutable_datetime',
            'profile_image_reviewed_at' => 'immutable_datetime',
            'password' => 'hashed',
        ];
    }

    /** Framework notifications use English. */
    public function preferredLocale(): string
    {
        return 'en';
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function hostCallPlan(): BelongsTo
    {
        return $this->belongsTo(HostCallPlan::class, 'host_call_plan_id');
    }

    public function hostCallPlanSelections(): HasMany
    {
        return $this->hasMany(HostCallPlanSelection::class, 'host_user_id')->latest('selected_at');
    }

    public function agreementAcceptances(): HasMany
    {
        return $this->hasMany(UserAgreementAcceptance::class);
    }

    public function hostPayoutAccount(): HasOne
    {
        return $this->hasOne(HostPayoutAccount::class);
    }

    public function pushDevices(): HasMany
    {
        return $this->hasMany(PushDevice::class);
    }

    public function walletAccounts(): HasMany
    {
        return $this->hasMany(WalletAccount::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(UserStatusHistory::class)->latest();
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(UserNotification::class);
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(UserInteraction::class);
    }

    public function sentInterests(): HasMany
    {
        return $this->hasMany(Interest::class, 'user_id');
    }

    public function receivedInterests(): HasMany
    {
        return $this->hasMany(Interest::class, 'target_user_id');
    }

    public function communityPosts(): HasMany
    {
        return $this->hasMany(CommunityPost::class);
    }

    public function stories(): HasMany
    {
        return $this->hasMany(Story::class);
    }
}
