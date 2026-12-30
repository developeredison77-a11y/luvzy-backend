<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class UserReport extends Model
{
    public const CHILD_SAFETY_PERMISSION = 'reports.child_safety.review';

    public const SOURCE_PROFILE = 'profile';

    public const SOURCE_CHAT = 'chat';

    public const SOURCE_CALL = 'call';

    public const SOURCE_RANDOM_MATCH = 'random_match';

    public const SOURCE_STORY = 'story';

    public const SOURCE_STORY_COMMENT = 'story_comment';

    public const SOURCES = [
        self::SOURCE_PROFILE, self::SOURCE_CHAT, self::SOURCE_CALL, self::SOURCE_RANDOM_MATCH, self::SOURCE_STORY, self::SOURCE_STORY_COMMENT,
    ];

    public const ESCALATION_ESCALATED = 'escalated';

    public const ESCALATION_AUTHORITY_REPORTED = 'authority_reported';

    public const ESCALATION_CLOSED_NO_ACTION = 'closed_no_action';

    public const ESCALATION_STATUSES = [self::ESCALATION_ESCALATED, self::ESCALATION_AUTHORITY_REPORTED, self::ESCALATION_CLOSED_NO_ACTION];

    protected $fillable = [
        'reporter_user_id', 'reported_user_id', 'category', 'description', 'status', 'priority', 'assigned_admin_user_id',
        'source', 'source_reference_id', 'call_session_id', 'content_snapshot', 'is_sensitive', 'escalation_status',
        'escalated_at', 'escalated_by_admin_user_id', 'authority_reported_at', 'authority_reference', 'legal_hold',
    ];

    protected $hidden = ['authority_reference'];

    protected $attributes = ['is_sensitive' => false, 'legal_hold' => false];

    protected function casts(): array
    {
        return [
            'is_sensitive' => 'boolean',
            'legal_hold' => 'boolean',
            'escalated_at' => 'immutable_datetime',
            'authority_reported_at' => 'immutable_datetime',
            'authority_reference' => 'encrypted',
        ];
    }

    /**
     * Hides child safety reports from admins without the permission (and from a missing admin).
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, ?AdminUser $admin): void
    {
        if ($admin?->hasPermission(self::CHILD_SAFETY_PERMISSION) !== true) {
            $query->where($query->qualifyColumn('is_sensitive'), false);
        }
    }

    /** @param  Builder<self>  $query */
    public function scopeSensitive(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_sensitive'), true);
    }

    /**
     * Unresolved child safety reports.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpenSensitive(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), ['open', 'under_review'])
            ->where($query->qualifyColumn('is_sensitive'), true);
    }

    /**
     * Unresolved child safety or urgent reports.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpenSevere(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), ['open', 'under_review'])
            ->where(fn (Builder $severe) => $severe
                ->where($query->qualifyColumn('is_sensitive'), true)
                ->orWhere($query->qualifyColumn('priority'), 'urgent'));
    }

    /**
     * Reports whose evidence outlives a self-deletion: unresolved serious ones, and, whatever their status, those on
     * legal hold or escalated.
     *
     * @param  Builder<self>  $query
     */
    public function scopeEvidenceHold(Builder $query): void
    {
        $query->where(fn (Builder $held) => $held
            ->where(fn (Builder $open) => $open->openSevere())
            ->orWhere($query->qualifyColumn('legal_hold'), true)
            ->orWhereIn($query->qualifyColumn('escalation_status'), [self::ESCALATION_ESCALATED, self::ESCALATION_AUTHORITY_REPORTED]));
    }

    public function callSession(): BelongsTo
    {
        return $this->belongsTo(CallSession::class);
    }

    public function escalatedBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'escalated_by_admin_user_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function reportedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'assigned_admin_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(UserReportMessage::class)->orderBy('sent_at')->orderBy('id');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(UserReportStatusHistory::class)->latest();
    }
}
