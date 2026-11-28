<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OperationalExpense extends Model
{
    protected $fillable = [
        'name', 'idempotency_key', 'category', 'amount_minor', 'currency_code', 'recurrence', 'period_start',
        'period_end', 'description', 'payment_status', 'paid_at', 'created_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'created_by_admin_id');
    }
}
