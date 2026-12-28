<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\User;
use App\Models\UserStatusHistory;
use App\Services\Account\AccountDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Members and rows used by the account deletion tests. All data is synthetic. */
trait DeletionFixtures
{
    private function member(string $type = 'boy', array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => 'Test '.ucfirst($type)]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'chat_enabled' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->refresh();
    }

    private function deleteAccount(User $user, string $source = 'app'): void
    {
        app(AccountDeletionService::class)->close($user, 'Synthetic reason', $source);
    }

    private function suspendByAdmin(User $user): void
    {
        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Admin', 'email' => 'a'.uniqid().'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $user->forceFill(['status' => 'suspended'])->save();
        UserStatusHistory::query()->create([
            'user_id' => $user->id, 'admin_user_id' => $adminId, 'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'Synthetic violation',
        ]);
    }

    private function withdrawal(User $user, string $status): int
    {
        return DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $user->id, 'amount_minor' => 50_000, 'currency' => 'INR',
            'status' => $status, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
