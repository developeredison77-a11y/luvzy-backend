<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CompletesWithdrawals
{
    /** Inserts one withdrawal for the user; only "completed" counts towards host plan eligibility. */
    protected function withdrawal(User $user, int $amountMinor, string $status = 'completed'): void
    {
        DB::table('withdrawal_requests')->insert([
            'request_reference' => (string) Str::uuid(), 'user_id' => $user->id, 'amount_minor' => $amountMinor, 'currency' => 'INR',
            'status' => $status, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
