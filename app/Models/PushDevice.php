<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

/** An app install that can receive pushes. `fid` is the Firebase registration id; never log or return it. */
final class PushDevice extends Model
{
    protected $fillable = ['user_id', 'personal_access_token_id', 'fid', 'platform', 'app_version', 'last_seen_at', 'notifications_permission', 'incoming_call_channel', 'full_screen_intent'];

    protected $hidden = ['fid'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime'];
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'personal_access_token_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
