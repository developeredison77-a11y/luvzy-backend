<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountDeletion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class PendingWithdrawalDeletionRefusedTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    public function test_every_reserved_status_refuses_and_a_settled_one_does_not(): void
    {
        $user = $this->member('girl');
        $id = $this->withdrawal($user, 'pending');

        foreach (['pending', 'under_review', 'approved', 'processing'] as $status) {
            DB::table('withdrawal_requests')->where('id', $id)->update(['status' => $status]);
            $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])
                ->assertUnprocessable()->assertJsonValidationErrors('account');
            $this->assertSame('active', $user->fresh()->status);
        }
        $this->assertSame(0, AccountDeletion::query()->count());

        DB::table('withdrawal_requests')->where('id', $id)->update(['status' => 'completed']);
        $this->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertOk();
        $this->assertSame('deleted', $user->fresh()->status);
    }
}
