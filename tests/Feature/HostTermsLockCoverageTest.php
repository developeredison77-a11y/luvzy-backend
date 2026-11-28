<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Independent coverage for the Host Terms lock: write endpoints, allowlist, throttle, idempotency and payload privacy. */
final class HostTermsLockCoverageTest extends TestCase
{
    use RefreshDatabase;

    private const VERSION = '2026-11-24';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        RateLimiter::clear('host-terms-accept');
    }

    public function test_a_locked_girl_cannot_reach_representative_write_endpoints(): void
    {
        $girl = $this->member('girl', true);
        $boy = $this->member('boy', true);
        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id]);
        $this->actingAs($girl);

        $writes = [
            ['patch', '/api/v1/home/profile', ['city' => 'Pune']],
            ['patch', '/api/v1/home/presence', ['online' => true]],
            ['post', '/api/v1/chat/conversations', ['participant_id' => $boy->id]],
            ['post', '/api/v1/chat/conversations/'.$conversation->id.'/messages', ['body' => 'hi']],
            // Withdrawals and the payout account stay open on purpose: see HostTermsExposureTest.
            ['put', '/api/v1/host/plans/selection', []],
        ];
        foreach ($writes as [$method, $path, $payload]) {
            $this->{$method.'Json'}($path, $payload)->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        }
        $this->assertSame(0, $conversation->messages()->count());
        $this->assertSame('girl', $girl->fresh()->profile->account_type);
        $this->assertNotSame('Pune', $girl->fresh()->profile->city);
    }

    public function test_a_locked_girl_can_still_post_support_and_request_account_deletion(): void
    {
        $girl = $this->member('girl', true);
        $this->actingAs($girl);

        $this->assertNotSame(403, $this->postJson('/api/v1/support/requests', [])->status());
        $this->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertOk();
    }

    public function test_the_accept_route_is_throttled(): void
    {
        $girl = $this->member('girl', true);
        $this->actingAs($girl);

        $last = null;
        for ($i = 0; $i < 12; $i++) {
            $last = $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true]);
        }
        $this->assertSame(429, $last->status());
        $this->assertSame(1, UserAgreementAcceptance::query()->where('user_id', $girl->id)->count());
    }

    public function test_repeat_acceptance_keeps_one_row_with_the_original_evidence(): void
    {
        $girl = $this->member('girl', true);
        $this->actingAs($girl);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $first = UserAgreementAcceptance::query()->sole();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        $this->assertSame(1, UserAgreementAcceptance::query()->count());
        $this->assertSame($first->ip_address, UserAgreementAcceptance::query()->sole()->ip_address);
        $this->assertSame(config('legal.host_terms.sha256'), $first->document_sha256);
    }

    public function test_accepted_false_and_wrong_types_are_422(): void
    {
        $this->actingAs($this->member('girl', true));

        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => false])->assertUnprocessable();
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => ['x'], 'accepted' => true])->assertUnprocessable();
        $this->assertSame(0, UserAgreementAcceptance::query()->count());
    }

    public function test_there_is_no_backfill_and_existing_users_have_no_acceptance(): void
    {
        $this->member('girl', true);
        $this->member('boy', true);
        $this->assertSame(0, UserAgreementAcceptance::query()->count());
    }

    public function test_every_auth_payload_for_a_boy_has_a_null_host_terms_and_never_leaks_evidence(): void
    {
        $boy = $this->member('boy', true);
        $this->actingAs($boy);

        foreach (['/api/v1/auth/me', '/api/v1/app/auth/me'] as $path) {
            $json = $this->getJson($path)->assertOk()->json('user');
            $this->assertArrayHasKey('host_terms', $json);
            $this->assertNull($json['host_terms']);
        }
    }

    public function test_the_girl_me_payload_never_contains_ip_or_user_agent_keys(): void
    {
        $girl = $this->member('girl', true, accepted: true);
        $this->actingAs($girl);

        foreach (['/api/v1/auth/me', '/api/v1/app/auth/me'] as $path) {
            $body = $this->getJson($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('ip_address', $body);
            $this->assertStringNotContainsString('user_agent', $body);
            $this->assertStringContainsString('accepted', $body);
        }
    }

    private function member(string $type, bool $verified, bool $accepted = false): User
    {
        $user = $accepted ? User::factory()->acceptedHostTerms()->create() : User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => $verified])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->fresh();
    }
}
