<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One provider metric for one day. `date` stays a plain Y-m-d string so it compares the same on MySQL and SQLite. */
final class AccountAnalyticsSnapshot extends Model
{
    protected $table = 'account_analytics_snapshots';

    protected $fillable = ['provider', 'scope', 'date', 'metric', 'value', 'unit', 'source', 'meta', 'synced_at'];

    protected function casts(): array
    {
        return [
            'value' => 'float',
            'meta' => 'array',
            'synced_at' => 'immutable_datetime',
        ];
    }
}
