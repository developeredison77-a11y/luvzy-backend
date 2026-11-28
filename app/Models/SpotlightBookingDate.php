<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SpotlightBookingDate extends Model
{
    protected $fillable = ['booking_id', 'spotlight_date'];

    protected function casts(): array
    {
        return ['spotlight_date' => 'immutable_date'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(SpotlightBooking::class);
    }
}
