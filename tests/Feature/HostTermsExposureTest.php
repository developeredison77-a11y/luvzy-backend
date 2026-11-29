<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\HostCallPlan;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Services\Legal\HostTermsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * A host who has not accepted the current Host Terms must not be reachable (chat, packs, lists, cards) while she can
 * still view and withdraw the money she already earned.
 */
final class HostTermsExposureTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const VERSION = '2026-11-24';

    private const UNAVAILABLE = 'This member is not available for chat right now.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        RateLimiter::clear('host-terms-accept');
    }

    // ---------------------------------------------------------------- chat

    public function test_a_boy_cannot_open_a_chat_with_a_locked_host_until_she_accepts(): void
    {
        $boy = $this->boy(50);
        $girl = $this->lockedGirl();

        $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])
            ->assertForbidden()->assertJsonPath('message', self::UNAVAILABLE);
        $this->assertSame(0, ChatConversation::query()->count());

        $this->accept($girl);

        $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk();
        $this->assertSame(1, ChatConversation::query()->count());
    }

    public function test_a_boy_cannot_message_or_buy_a_pack_from_a_locked_host_and_nothing_moves(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->forceFill(['chat_message_limit' => 2, 'chat_coins_per_package' => 10, 'is_active' => true])->save();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $conversation = (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])
            ->assertOk()->json('data.id');
        $this->send($boy, $conversation, 'free-0001')->assertCreated();
        $this->send($boy, $conversation, 'free-0002')->assertCreated();
        $this->assertSame(2, DB::table('chat_messages')->count());

        // A new version is published: she is locked.
        $this->lock($girl);
        // The 2 messages above paid for one package automatically (her earnings and that grant are the baseline).
        $coinsBefore = $this->coinBalance($boy);
        $earningsBefore = $this->earningsBalance($girl);
        $extensionsBefore = DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->count();
        $ledgerBefore = DB::table('wallet_ledger_entries')->count();

        $this->send($boy, $conversation, 'locked-0001')->assertForbidden()->assertJsonPath('message', self::UNAVAILABLE);
        $this->buy($boy, $conversation, 'pack-0001')->assertForbidden()->assertJsonPath('message', self::UNAVAILABLE);

        $this->assertSame(2, DB::table('chat_messages')->count());
        $this->assertSame($coinsBefore, $this->coinBalance($boy));
        $this->assertSame($earningsBefore, $this->earningsBalance($girl));
        $this->assertSame($ledgerBefore, DB::table('wallet_ledger_entries')->count());
        $this->assertSame($extensionsBefore, DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->count());

        // After she accepts, the same boy can buy the pack and write again.
        $this->accept($girl);
        $this->buy($boy, $conversation, 'pack-0002')->assertOk();
        $this->assertSame($coinsBefore - 10, $this->coinBalance($boy));
        $this->assertGreaterThan($earningsBefore, $this->earningsBalance($girl));
        $this->send($boy, $conversation, 'after-0001')->assertCreated();
        $this->assertSame(3, DB::table('chat_messages')->count());
    }

    // ---------------------------------------------------------------- lists and cards

    public function test_a_locked_host_is_absent_from_online_active_and_random_call_lists_until_she_accepts(): void
    {
        $boy = $this->boy(50);
        $locked = $this->lockedGirl(['name' => 'Locked Lila']);
        $open = $this->girl(true, ['name' => 'Open Olive']);
        $this->actingAs($boy);

        $lists = [
            '/api/v1/home/active-profiles' => 'name',
            '/api/v1/home/random-call-profiles?mode=video' => 'name',
            '/api/v1/home/explore?online_only=1&per_page=24' => 'name',
        ];
        foreach ($lists as $path => $key) {
            $names = collect($this->getJson($path)->assertOk()->json('data'))->pluck($key)->all();
            $this->assertContains('Open Olive', $names, $path);
            $this->assertNotContains('Locked Lila', $names, $path);
        }
        $this->assertSame(1, $this->getJson('/api/v1/home/active-profiles')->json('online_count'));

        $this->accept($locked);
        $this->actingAs($boy);

        foreach ($lists as $path => $key) {
            $names = collect($this->getJson($path)->assertOk()->json('data'))->pluck($key)->all();
            $this->assertContains('Locked Lila', $names, $path);
            $this->assertContains($open->name, $names, $path);
        }
        $this->assertSame(2, $this->getJson('/api/v1/home/active-profiles')->json('online_count'));
    }

    public function test_active_profile_items_carry_a_member_reference_that_opens_the_profile(): void
    {
        $boy = $this->boy(50);
        $girl = $this->girl(true, ['name' => 'Open Olive']);
        $this->actingAs($boy);

        $item = collect($this->getJson('/api/v1/home/active-profiles')->assertOk()->json('data'))->firstWhere('name', 'Open Olive');
        $this->assertSame($girl->id, $item['id']);
        $this->assertSame($girl->handle(), $item['handle']);
        $this->assertNotEmpty($item['handle']);
        $this->getJson('/api/v1/home/profiles/'.$item['handle'])->assertOk()->assertJsonPath('data.id', $girl->id);
        $this->getJson('/api/v1/home/profiles/'.$item['id'])->assertOk();
    }

    public function test_a_locked_hosts_explore_and_profile_cards_offer_no_chat_or_call(): void
    {
        $boy = $this->boy(50);
        $locked = $this->lockedGirl(['name' => 'Locked Lila', 'chat_enabled' => true]);
        $open = $this->girl(true, ['name' => 'Open Olive', 'chat_enabled' => true]);
        $this->actingAs($boy);

        $cards = collect($this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame([], $cards['Locked Lila']['available_actions']);
        $this->assertEqualsCanonicalizing(['video', 'audio', 'chat'], $cards['Open Olive']['available_actions']);
        $this->assertSame($open->id, $cards['Open Olive']['id']);

        $this->getJson('/api/v1/home/profiles/'.$locked->id)->assertOk()->assertJsonPath('data.available_actions', []);
        $this->getJson('/api/v1/home/profiles/'.$open->id)->assertOk()
            ->assertJsonPath('data.available_actions', ['video', 'audio', 'chat']);

        $this->accept($locked);
        $this->actingAs($boy);
        $this->getJson('/api/v1/home/profiles/'.$locked->id)->assertOk()
            ->assertJsonPath('data.available_actions', ['video', 'audio', 'chat']);
    }

    public function test_a_locked_host_is_reported_offline_on_explore_and_profile_cards_though_her_presence_stays_online(): void
    {
        $boy = $this->boy(50);
        $locked = $this->lockedGirl(['name' => 'Locked Lila']);
        $open = $this->girl(true, ['name' => 'Open Olive']);
        $this->actingAs($boy);

        $this->assertSame('online', $locked->fresh()->presence_status);
        $cards = collect($this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->json('data'))->keyBy('name');
        $this->assertFalse($cards['Locked Lila']['online']);
        $this->assertTrue($cards['Open Olive']['online']);
        $this->getJson('/api/v1/home/profiles/'.$locked->id)->assertOk()->assertJsonPath('data.online', false);
        $this->getJson('/api/v1/home/profiles/'.$open->id)->assertOk()->assertJsonPath('data.online', true);

        $this->accept($locked);
        $this->actingAs($boy);
        $cards = collect($this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->json('data'))->keyBy('name');
        $this->assertTrue($cards['Locked Lila']['online']);
        $this->getJson('/api/v1/home/profiles/'.$locked->id)->assertOk()->assertJsonPath('data.online', true);
    }

    // ---------------------------------------------------------------- idempotent replays

    public function test_replaying_a_completed_pack_purchase_after_the_host_is_locked_returns_the_original_and_never_debits_twice(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->forceFill(['chat_message_limit' => 2, 'chat_coins_per_package' => 10, 'is_active' => true])->save();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $conversation = (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])
            ->assertOk()->json('data.id');
        $original = $this->buy($boy, $conversation, 'pack-0001')->assertOk()->json('data');
        $coinsAfterPurchase = $this->coinBalance($boy);
        $earningsAfterPurchase = $this->earningsBalance($girl);
        $ledger = DB::table('wallet_ledger_entries')->count();
        $this->assertSame(40, $coinsAfterPurchase);

        $this->lock($girl);

        // The retry of the SAME purchase gets the original result back, with no second debit or grant.
        $replay = $this->buy($boy, $conversation, 'pack-0001')->assertOk()->json('data');
        $this->assertSame($original['id'], $replay['id']);
        $this->assertSame($original['messaging']['remaining'], $replay['messaging']['remaining']);
        $this->assertSame($coinsAfterPurchase, $this->coinBalance($boy));
        $this->assertSame($earningsAfterPurchase, $this->earningsBalance($girl));
        $this->assertSame($ledger, DB::table('wallet_ledger_entries')->count());
        $this->assertSame(1, DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->count());

        // A NEW purchase (or a new message) is still refused.
        $this->buy($boy, $conversation, 'pack-0002')->assertForbidden()->assertJsonPath('message', self::UNAVAILABLE);
        $this->send($boy, $conversation, 'locked-0001')->assertForbidden()->assertJsonPath('message', self::UNAVAILABLE);
        $this->assertSame($coinsAfterPurchase, $this->coinBalance($boy));
        $this->assertSame(1, DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->count());
        $this->assertSame(0, DB::table('chat_messages')->count());
    }

    public function test_replaying_a_sent_message_after_the_host_is_locked_returns_the_original_without_a_duplicate(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->forceFill(['chat_message_limit' => 2, 'chat_coins_per_package' => 10, 'is_active' => true])->save();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $conversation = (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])
            ->assertOk()->json('data.id');
        $original = $this->send($boy, $conversation, 'free-0001')->assertCreated()->json('data');
        $this->assertSame(1, DB::table('chat_messages')->count());

        $this->lock($girl);

        $replay = $this->send($boy, $conversation, 'free-0001')->assertSuccessful()->json('data');
        $this->assertSame($original['id'], $replay['id']);
        $this->assertSame(1, DB::table('chat_messages')->count());
        $this->assertSame(1, (int) DB::table('chat_message_allowance_grants')->sum('messages_used'));

        // A new message is still refused; a stranger cannot replay someone else's key either.
        $this->send($boy, $conversation, 'free-0002')->assertForbidden()->assertJsonPath('message', self::UNAVAILABLE);
        $this->assertSame(1, DB::table('chat_messages')->count());
        $stranger = $this->boy(50);
        $this->send($stranger, $conversation, 'free-0001')->assertForbidden();
    }

    // ---------------------------------------------------------------- earnings stay reachable

    public function test_a_locked_verified_host_can_view_earnings_manage_her_payout_account_and_withdraw(): void
    {
        $host = $this->lockedGirl();
        $this->earningsWallet($host, 100_000);
        $this->actingAs($host);

        foreach (['earnings/overview', 'earnings/statistics', 'earnings/chart?period=7d', 'earnings/transactions', 'withdrawals/eligibility', 'withdrawals', 'payout-account'] as $path) {
            $this->getJson('/api/v1/host/'.$path)->assertOk();
        }
        $this->getJson('/api/v1/host/earnings/overview')->assertJsonPath('data.available_balance', '1000.00');

        $this->postJson('/api/v1/host/payout-account', [
            'account_holder_name' => 'Locked Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'ifsc_code' => 'ABCD0123456',
        ])->assertCreated()->assertJsonPath('data.payout_account.verification_status', 'pending');

        // Once the team verified the account, she can withdraw what she earned without accepting anything.
        $payout = HostPayoutAccount::query()->where('user_id', $host->id)->firstOrFail();
        $payout->forceFill(['verification_status' => 'verified', 'verified_at' => now()])->save();
        $this->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'locked-host-withdrawal-1'])
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertSame(50_000, $this->earningsBalance($host));
        $this->assertFalse(app(HostTermsService::class)->hasAcceptedCurrent($host));

        // The lock still applies to everything else.
        $this->patchJson('/api/v1/home/profile', ['city' => 'Pune'])->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->putJson('/api/v1/host/plans/selection', [])->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'host_terms_required');
    }

    public function test_a_pending_girl_is_still_blocked_from_earnings_payout_and_withdrawals(): void
    {
        $girl = $this->person('girl', ['is_verified' => false, 'is_paid_host' => true]);
        $this->earningsWallet($girl, 100_000);
        $this->actingAs($girl);

        foreach (['earnings/overview', 'earnings/statistics', 'earnings/chart?period=7d', 'earnings/transactions', 'withdrawals/eligibility', 'withdrawals', 'payout-account'] as $path) {
            $this->getJson('/api/v1/host/'.$path)->assertForbidden()->assertJsonPath('code', 'verification_pending');
        }
        $this->postJson('/api/v1/host/payout-account', [])->assertForbidden()->assertJsonPath('code', 'verification_pending');
        $this->postJson('/api/v1/host/withdrawals', [])->assertForbidden()->assertJsonPath('code', 'verification_pending');
        $this->assertSame(0, HostPayoutAccount::query()->count());
    }

    // ---------------------------------------------------------------- user agent

    public function test_an_invalid_utf8_user_agent_is_stored_scrubbed_without_error(): void
    {
        $girl = $this->lockedGirl();

        $this->actingAs($girl)
            ->withHeaders(['User-Agent' => "Odd\xC3\x28Agent\xFF/1.0"])
            ->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])
            ->assertOk()->assertJsonPath('host_terms.status', 'accepted');

        $stored = (string) DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->value('user_agent');
        $this->assertNotSame('', $stored);
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));
        $this->assertStringStartsWith('Odd', $stored);
    }

    public function test_a_very_long_multibyte_user_agent_is_cut_to_500_characters(): void
    {
        $girl = $this->lockedGirl();

        $this->actingAs($girl)
            ->withHeaders(['User-Agent' => str_repeat('é', 800)])
            ->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])
            ->assertOk();

        $stored = (string) DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->value('user_agent');
        $this->assertSame(500, mb_strlen($stored));
    }

    // ---------------------------------------------------------------- helpers

    /** An online, verified, paid host with a call plan who has NOT accepted the current Host Terms. */
    private function lockedGirl(array $attributes = []): User
    {
        $girl = $this->girl(true, $attributes);
        $this->lock($girl);

        return $girl->fresh(['profile', 'hostCallPlan']);
    }

    /** Simulates a new Host Terms version: her acceptance of the current one no longer exists. */
    private function lock(User $girl): void
    {
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();
        $this->assertSame(0, UserAgreementAcceptance::query()->where('user_id', $girl->id)->count());
    }

    private function accept(User $girl): void
    {
        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
    }

    private function send(User $from, int $conversation, string $key)
    {
        return $this->actingAs($from)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello there', 'idempotency_key' => 'exposure-'.$key]);
    }

    private function buy(User $boy, int $conversation, string $key)
    {
        return $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'exposure-'.$key]);
    }

    private function earningsWallet(User $host, int $paise): void
    {
        DB::table('wallet_accounts')->insert([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => $paise, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
