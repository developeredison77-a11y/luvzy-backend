<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

final class ActiveMemberMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspended_member_token_is_rejected_and_revoked_on_every_member_route_group(): void
    {
        $user = $this->member();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        $user->forceFill(['status' => 'suspended'])->save();
        Auth::forgetGuards();

        $this->withToken($token)->getJson('/api/v1/wallet')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Your account is not active.');
        $this->assertSame(0, $user->tokens()->count());

        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_suspended_member_session_is_rejected_on_calls_and_wallet_routes(): void
    {
        $user = $this->member(['status' => 'suspended']);

        $this->actingAs($user)->getJson('/api/v1/calls')->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/v1/wallet/transactions')->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/v1/notifications')->assertUnauthorized();
    }

    public function test_active_member_is_unaffected(): void
    {
        $user = $this->member();

        $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk();
        $this->actingAs($user)->getJson('/api/v1/calls')->assertOk();
    }

    private function member(array $attributes = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$attributes])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }
}
