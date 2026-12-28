<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\HostPayoutAccount;
use App\Models\UserProfile;

/** A verified payout account for a host, so a hand-built withdrawal row can be approved (approval needs an account on file). */
final class PayoutAccountFixture
{
    /** The host's verified account (created once per host; the same account when a host has several requests). */
    public static function verifiedFor(int $userId, string $accountNumber = '123456789012', string $ifsc = 'ABCD0123456'): int
    {
        // Approval and payment also need a host with a confirmed adult birth date (TestCase fills it in).
        UserProfile::query()->where('user_id', $userId)->first() ?? UserProfile::query()->create(['user_id' => $userId, 'account_type' => 'girl']);
        $existing = HostPayoutAccount::query()->where('user_id', $userId)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return HostPayoutAccount::query()->forceCreate([
            'user_id' => $userId, 'account_holder_name' => 'Fixture Host', 'bank_name' => 'Example Bank', 'account_number' => $accountNumber,
            'account_number_last4' => substr($accountNumber, -4), 'ifsc_code' => $ifsc, 'verification_status' => 'verified', 'verified_at' => now(),
        ])->id;
    }
}
