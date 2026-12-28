<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountDeletion;
use App\Models\CallSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class ActiveCallDeletionRefusedTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    public function test_a_ringing_or_ongoing_call_refuses_deletion_and_changes_nothing(): void
    {
        foreach ([CallSession::STATUS_RINGING, CallSession::STATUS_ONGOING] as $status) {
            $user = $this->member('girl', ['phone_number' => '+9198'.random_int(10000000, 99999999)]);
            $peer = $this->member();
            $user->createToken('luvzy-mobile');
            CallSession::query()->create([
                'caller_id' => $peer->id, 'callee_id' => $user->id, 'type' => 'audio', 'mode' => 'direct', 'status' => $status,
                'channel_name' => 'ch_'.Str::random(20), 'idempotency_key' => Str::random(20), 'ring_expires_at' => now()->addSeconds(45),
                'answered_at' => $status === 'ongoing' ? now() : null, 'caller_last_seen_at' => now(), 'callee_last_seen_at' => now(),
            ]);

            $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])
                ->assertUnprocessable()->assertJsonValidationErrors('account');

            $fresh = $user->fresh();
            $this->assertSame('active', $fresh->status);
            $this->assertNotNull($fresh->phone_number);
            $this->assertSame(1, $user->tokens()->count());
            $this->assertSame(0, AccountDeletion::query()->count());
        }
    }
}
