<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The caller's rating of the host for one completed call, or a skip marker (`skipped`, no stars). */
final class CallRating extends Model
{
    protected $fillable = ['call_session_id', 'rater_user_id', 'rated_user_id', 'stars', 'comment', 'skipped'];

    protected function casts(): array
    {
        return ['stars' => 'integer', 'skipped' => 'boolean'];
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(CallSession::class, 'call_session_id');
    }

    public function rater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rater_user_id');
    }

    public function rated(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_user_id');
    }
}
