<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StoryReport extends Model
{
    protected $fillable = ['story_id', 'reporter_user_id', 'category', 'description', 'status', 'priority', 'assigned_admin_user_id', 'dedupe_key', 'is_sensitive', 'legal_hold'];

    protected $attributes = ['is_sensitive' => false, 'legal_hold' => false];

    protected function casts(): array
    {
        return ['is_sensitive' => 'boolean', 'legal_hold' => 'boolean'];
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
     * Reports whose evidence outlives a self-deletion: unresolved serious ones, and those on legal hold whatever their status.
     *
     * @param  Builder<self>  $query
     */
    public function scopeEvidenceHold(Builder $query): void
    {
        $query->where(fn (Builder $held) => $held
            ->where(fn (Builder $open) => $open->openSevere())
            ->orWhere($query->qualifyColumn('legal_hold'), true));
    }

    public function story(): BelongsTo
    {
        return $this->belongsTo(Story::class)->withTrashed();
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'assigned_admin_user_id');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(StoryReportStatusHistory::class)->latest('created_at');
    }
}
