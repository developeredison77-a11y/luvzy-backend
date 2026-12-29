<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

final class WithdrawalRequest extends Model
{
    /** Written once (at creation, or when the payout is recorded) and never changed afterwards. */
    private const WRITE_ONCE = ['service_fee_bps', 'service_fee_minor', 'handling_charge_minor', 'net_payable_minor', 'payment_proof_id'];

    protected $fillable = [];

    protected static function booted(): void
    {
        self::updating(static function (self $withdrawal): void {
            foreach (self::WRITE_ONCE as $column) {
                if ($withdrawal->isDirty($column) && $withdrawal->getRawOriginal($column) !== null) {
                    throw new LogicException('The '.$column.' of a withdrawal cannot be changed.');
                }
            }
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'requested_at' => 'immutable_datetime', 'suggested_payout_at' => 'immutable_datetime', 'reviewed_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime', 'service_fee_bps' => 'integer', 'service_fee_minor' => 'integer', 'handling_charge_minor' => 'integer', 'net_payable_minor' => 'integer', 'payment_proof_id' => 'integer'];
    }

    /** Rows from before the fee existed have no snapshot: nothing was deducted, so the net is the gross. */
    public function feeRecorded(): bool
    {
        return $this->net_payable_minor !== null;
    }

    public function serviceFeeMinor(): int
    {
        return (int) ($this->service_fee_minor ?? 0);
    }

    public function handlingChargeMinor(): int
    {
        return (int) ($this->handling_charge_minor ?? 0);
    }

    public function netPayableMinor(): int
    {
        return (int) ($this->net_payable_minor ?? $this->amount_minor);
    }

    public function paymentProofs(): HasMany
    {
        return $this->hasMany(WithdrawalPaymentProof::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'reviewed_by_admin_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(WithdrawalStatusHistory::class)->latest();
    }

    public function payoutDetails(): HasOne
    {
        return $this->hasOne(WithdrawalPayoutDetails::class);
    }

    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(HostPayoutAccount::class, 'payout_account_id');
    }
}
