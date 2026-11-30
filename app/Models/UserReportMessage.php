<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A snapshot of one chat message attached to a member report, so evidence survives later edits or deletion. */
final class UserReportMessage extends Model
{
    protected $fillable = ['user_report_id', 'chat_message_id', 'conversation_id', 'sender_id', 'body_snapshot', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'immutable_datetime'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(UserReport::class, 'user_report_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
