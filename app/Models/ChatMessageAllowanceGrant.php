<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ChatMessageAllowanceGrant extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'conversation_id', 'host_user_id', 'host_call_plan_id', 'wallet_ledger_entry_id',
        'grant_type', 'plan_name_snapshot', 'plan_snapshot', 'messages_granted', 'messages_used',
        'coins_charged', 'price_coins', 'paid_at', 'idempotency_key', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'plan_snapshot' => 'array',
            'messages_granted' => 'integer',
            'messages_used' => 'integer',
            'coins_charged' => 'integer',
            'price_coins' => 'integer',
            'paid_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    public function hostPlan(): BelongsTo
    {
        return $this->belongsTo(HostCallPlan::class, 'host_call_plan_id');
    }

    public function walletLedgerEntry(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerEntry::class);
    }

    /** An open pack: messages are being used, the coins are debited when its last message is sent. */
    public function isUnpaid(): bool
    {
        // Coins already taken (a row written by the previous release during deploy) means it is paid, whatever paid_at says.
        return $this->paid_at === null && (int) $this->coins_charged <= 0 && $this->wallet_ledger_entry_id === null;
    }

    public function remainingMessages(): int
    {
        return max(0, $this->messages_granted - $this->messages_used);
    }
}
