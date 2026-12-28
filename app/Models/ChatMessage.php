<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ChatMessage extends Model
{
    protected $fillable = ['conversation_id', 'sender_id', 'recipient_id', 'body', 'idempotency_key', 'read_at', 'delivered_at', 'removed_at'];

    protected function casts(): array
    {
        return ['read_at' => 'immutable_datetime', 'delivered_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime'];
    }

    /** The text was erased (the sender deleted her account). */
    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
