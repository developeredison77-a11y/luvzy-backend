<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserProfile extends Model
{
    protected $fillable = ['user_id', 'account_type', 'date_of_birth', 'city', 'city_id', 'occupation', 'bio', 'interests', 'notifications_enabled', 'signup_latitude', 'signup_longitude', 'signup_location_accuracy_m'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'interests' => 'array', 'notifications_enabled' => 'boolean', 'signup_latitude' => 'encrypted', 'signup_longitude' => 'encrypted', 'signup_location_accuracy_m' => 'encrypted'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cityRecord(): BelongsTo
    {
        return $this->belongsTo(City::class, 'city_id');
    }
}
