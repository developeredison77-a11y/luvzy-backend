<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountDeletion;
use App\Models\AccountReregistrationBlock;
use App\Models\UserStatusHistory;
use App\Support\Auth\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class ReregistrationBlockWriteTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    public function test_only_a_member_suspended_by_an_admin_leaves_a_hashed_phone_block(): void
    {
        config(['legal.retention.reregistration_block_days' => 30]);
        $banned = $this->member('boy', ['phone_number' => '+919800000001']);
        $this->suspendByAdmin($banned);
        $this->deleteAccount($banned);

        $block = AccountReregistrationBlock::query()->sole();
        $this->assertSame(PhoneNumber::fingerprint('+919800000001'), $block->phone_hash);
        $this->assertSame(AccountReregistrationBlock::REASON_VIOLATION, $block->reason);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $block->blocked_until->getTimestamp(), 5);
        $this->assertTrue(AccountDeletion::query()->where('user_id', $banned->id)->sole()->violation);
    }

    public function test_an_ordinary_self_closed_or_reinstated_member_is_not_blocked(): void
    {
        $ordinary = $this->member('boy', ['phone_number' => '+919800000002']);
        $this->deleteAccount($ordinary);

        $selfClosed = $this->member('boy', ['phone_number' => '+919800000003', 'status' => 'suspended']);
        UserStatusHistory::query()->create(['user_id' => $selfClosed->id, 'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'Member requested account deletion.']);
        $this->deleteAccount($selfClosed);

        $reinstated = $this->member('boy', ['phone_number' => '+919800000004']);
        $this->suspendByAdmin($reinstated);
        $reinstated->forceFill(['status' => 'active'])->save();
        $this->deleteAccount($reinstated);

        $this->assertSame(0, AccountReregistrationBlock::query()->count());
    }
}
