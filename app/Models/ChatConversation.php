<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class ChatConversation extends Model
{
    protected $fillable = ['boy_user_id', 'girl_user_id'];

    public function boy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'boy_user_id');
    }

    public function girl(): BelongsTo
    {
        return $this->belongsTo(User::class, 'girl_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class, 'conversation_id')->latestOfMany();
    }

    public function allowanceGrants(): HasMany
    {
        return $this->hasMany(ChatMessageAllowanceGrant::class, 'conversation_id');
    }
}
