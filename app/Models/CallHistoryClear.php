<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A member's "clear call history" watermark: their own history hides calls with an id up to cleared_through_call_id. */
final class CallHistoryClear extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = ['user_id', 'cleared_through_call_id'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'cleared_through_call_id' => 'integer',
        ];
    }
}
