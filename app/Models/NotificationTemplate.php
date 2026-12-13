<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Notifications\AutomaticNotificationPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class NotificationTemplate extends Model
{
    use SoftDeletes;

    public const KIND_AUTOMATIC = 'automatic';

    public const KIND_CAMPAIGN = 'campaign';

    public const PURPOSE_TRANSACTIONAL = 'transactional';

    public const PURPOSE_PROMOTIONAL = 'promotional';

    protected $fillable = [
        'channel', 'title', 'message', 'created_by_admin_id', 'updated_by_admin_id',
        'key', 'category', 'kind', 'purpose', 'enabled', 'boys_enabled', 'girls_enabled',
        'title_boys', 'message_boys', 'title_girls', 'message_girls',
        'image_path', 'deep_link', 'placeholders', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'boys_enabled' => 'boolean',
            'girls_enabled' => 'boolean',
            'placeholders' => 'array',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // The automatic-notification policy caches template flags for 60 s: any change must show at once.
        $flush = static fn () => AutomaticNotificationPolicy::flush();
        self::saved($flush);
        self::deleted($flush);
        self::restored($flush);
    }

    /** @param  Builder<self>  $query */
    public function scopeAutomatic(Builder $query): void
    {
        $query->where('kind', self::KIND_AUTOMATIC);
    }

    /** @param  Builder<self>  $query */
    public function scopeCampaign(Builder $query): void
    {
        $query->where('kind', self::KIND_CAMPAIGN);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'created_by_admin_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'updated_by_admin_id');
    }
}
