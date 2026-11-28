<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SpotlightSetting extends Model
{
    protected $fillable = ['enabled', 'visible', 'pricing', 'minimum_days', 'maximum_days', 'advance_days', 'timezone', 'cancellation_policy'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'visible' => 'boolean', 'pricing' => 'array', 'minimum_days' => 'integer', 'maximum_days' => 'integer', 'advance_days' => 'integer'];
    }
}
