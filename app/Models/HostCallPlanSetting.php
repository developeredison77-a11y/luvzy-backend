<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class HostCallPlanSetting extends Model
{
    protected $table = 'host_call_plan_settings';

    protected $fillable = ['minimum_change_interval_days', 'chat_low_message_warning_threshold'];

    protected function casts(): array
    {
        return [
            'minimum_change_interval_days' => 'integer',
            'chat_low_message_warning_threshold' => 'integer',
        ];
    }
}
