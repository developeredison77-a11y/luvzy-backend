<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\CallSession;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Models\WalletLedgerEntry;
use Carbon\Carbon;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallRandomMatchTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const URL = '/api/v1/calls/random-match';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->seed(NotificationTemplateSeeder::class);
    }

    public function test_ineligible_hosts_are_never_returned(): void
    {
        $boy = $this->boy(500);
        $eligible = $this->girl();

        $this->girl(true, ['presence_status' => 'offline']);
        $this->girl(true, ['video_call_enabled' => false]);
        $this->girl(true, ['explore_visible' => false]);
        $this->girl(true, ['profile_image_path' => null]);
        $this->girl(true, ['is_verified' => false]);
        $this->girl(true, ['host_call_plan_id' => null]);
        $this->boy(500); // not a host
        $blockedByHost = $this->girl();
        $this->block($blockedByHost, $boy);
        $blockedByMember = $this->girl();
        $this->block($boy, $blockedByMember);
        $busy = $this->girl();
        $this->actingAs($this->boy(500))->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $busy->id, 'idempotency_key' => 'other-key-000001'])->assertCreated();
        $noTerms = $this->girl();
        DB::table('user_agreement_acceptances')->where('user_id', $noTerms->id)->where('agreement', UserAgreementAcceptance::AGREEMENT_HOST_TERMS)->delete();
        $underage = $this->girl();
        $underage->profile()->update(['date_of_birth' => now()->subYears(15)->toDateString()]);

        $this->actingAs($boy);
        for ($i = 0; $i < 6; $i++) {
            $response = $this->postJson(self::URL, ['type' => 'video'])->assertOk()
                ->assertJsonPath('data.match.name', $eligible->name)
                ->assertJsonPath('data.orbit', []);
            $this->assertSame($eligible->id, $this->idOfKey($response->json('data.match.profile_key')));
        }
    }

    public function test_a_girl_caller_is_forbidden(): void
    {
        $girl = $this->girl();
        $this->girl();

        $this->actingAs($girl)->postJson(self::URL, ['type' => 'video'])->assertForbidden();
    }

    public function test_excluded_keys_are_never_returned_and_garbage_keys_are_ignored(): void
    {
        $boy = $this->boy(500);
        $hosts = [$this->girl(), $this->girl(), $this->girl(false)];
        $this->actingAs($boy);

        $seen = [];
        for ($i = 0; $i < 3; $i++) {
            $key = $this->postJson(self::URL, ['type' => 'video', 'exclude' => [...$seen, 'garbage_key-123']])
                ->assertOk()->json('data.match.profile_key');
            $id = $this->idOfKey($key);
            $this->assertNotContains($id, array_map(fn (string $k): int => $this->idOfKey($k), $seen));
            $seen[] = $key;
        }
        $this->assertEqualsCanonicalizing(array_map(fn (User $h): int => $h->id, $hosts), array_map(fn (string $k): int => $this->idOfKey($k), $seen));

        // All three shown: exhausted.
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => $seen])
            ->assertConflict()->assertJsonPath('code', 'no_hosts_available')->assertJsonPath('exhausted', true);

        // A garbage key alone excludes nothing; the key of the same host re-encoded (new IV) still excludes it.
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => ['AAAA-garbage_key', 'x']])->assertOk();
        $reencoded = array_map(fn (string $k): string => $this->profileKey(User::query()->findOrFail($this->idOfKey($k))), $seen);
        $this->assertNotSame($seen, $reencoded);
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => $reencoded])->assertConflict()->assertJsonPath('exhausted', true);
    }

    public function test_more_than_50_exclude_keys_or_bad_input_is_a_validation_error(): void
    {
        $this->girl();
        $this->actingAs($this->boy(500));
        $key = $this->profileKey($this->girl());

        $this->postJson(self::URL, ['type' => 'video', 'exclude' => array_fill(0, 51, $key)])->assertUnprocessable()->assertJsonValidationErrors('exclude');
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => array_fill(0, 50, $key)])->assertOk();
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => ['has space!']])->assertUnprocessable()->assertJsonValidationErrors('exclude.0');
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => [str_repeat('a', 513)]])->assertUnprocessable()->assertJsonValidationErrors('exclude.0');
        $this->postJson(self::URL, ['type' => 'chat'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->postJson(self::URL, [])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->postJson(self::URL, ['type' => 'video', 'profile_key' => 'bad key'])->assertUnprocessable()->assertJsonValidationErrors('profile_key');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => 'bad token!'])->assertUnprocessable()->assertJsonValidationErrors('match_token');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => str_repeat('a', 1025)])->assertUnprocessable()->assertJsonValidationErrors('match_token');
    }

    public function test_insufficient_coins_reports_the_cheapest_rate_and_a_free_host_is_preferred(): void
    {
        $boy = $this->boy(25);
        $this->girl();

        // 25 coins cover an audio minute (20), not a video minute (40).
        $this->actingAs($boy)->postJson(self::URL, ['type' => 'video'])
            ->assertUnprocessable()->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 25)
            ->assertJsonValidationErrors('coins');
        $this->postJson(self::URL, ['type' => 'audio'])->assertOk()->assertJsonPath('data.match.coins_per_minute', 20);

        $free = $this->girl(false);
        $response = $this->postJson(self::URL, ['type' => 'video'])->assertOk()
            ->assertJsonPath('data.match.billable', false)->assertJsonPath('data.match.coins_per_minute', 0)
            ->assertJsonPath('data.match.is_paid_host', false)->assertJsonPath('data.balance', 25);
        $this->assertSame($free->id, $this->idOfKey($response->json('data.match.profile_key')));
    }

    public function test_paid_calling_not_ready_is_503_but_a_free_host_still_matches(): void
    {
        $this->girl();
        config(['agora.paid_enforcement_verified' => false]);
        $this->actingAs($this->boy(500));

        $this->postJson(self::URL, ['type' => 'video'])->assertStatus(503)->assertJsonPath('message', 'Calling is not configured yet.');

        $this->girl(false);
        $this->postJson(self::URL, ['type' => 'video'])->assertOk()->assertJsonPath('data.match.billable', false);
    }

    public function test_a_free_host_outside_the_random_sample_is_still_found(): void
    {
        // More paid hosts than the 20-host sample: the lone free host is often not sampled.
        for ($i = 0; $i < 25; $i++) {
            $this->girl();
        }
        $free = $this->girl(false);
        $this->actingAs($this->boy(0));

        for ($i = 0; $i < 5; $i++) {
            $response = $this->postJson(self::URL, ['type' => 'video'])->assertOk()
                ->assertJsonPath('data.match.billable', false);
            $this->assertSame($free->id, $this->idOfKey($response->json('data.match.profile_key')));
        }
    }

    public function test_disabled_agora_is_503(): void
    {
        $this->girl();
        config(['agora.app_id' => '', 'agora.app_certificate' => '']);

        $this->actingAs($this->boy(500))->postJson(self::URL, ['type' => 'video'])->assertStatus(503);
    }

    public function test_spending_paused_is_409_for_paid_hosts_only(): void
    {
        $boy = $this->boy(500);
        $boy->forceFill(['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => 'Chargeback'])->save();
        $paid = $this->girl();

        $this->actingAs($boy)->postJson(self::URL, ['type' => 'video'])
            ->assertConflict()->assertJsonPath('code', 'spending_paused');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $this->tokenFor($boy, $paid, 'video')])
            ->assertConflict()->assertJsonPath('code', 'spending_paused');

        $free = $this->girl(false);
        $response = $this->postJson(self::URL, ['type' => 'video'])->assertOk();
        $this->assertSame($free->id, $this->idOfKey($response->json('data.match.profile_key')));
    }

    public function test_no_hosts_reports_exhausted_only_when_eligible_hosts_were_all_excluded(): void
    {
        $this->actingAs($this->boy(500));
        $this->postJson(self::URL, ['type' => 'video'])->assertConflict()
            ->assertJsonPath('code', 'no_hosts_available')->assertJsonPath('exhausted', false);

        $host = $this->girl();
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => [$this->profileKey($host)]])->assertConflict()
            ->assertJsonPath('code', 'no_hosts_available')->assertJsonPath('exhausted', true);

        // A host only eligible for another call type is no match for video, and excluding it is not "exhausted".
        $this->girl(true, ['video_call_enabled' => false]);
        $host->forceFill(['presence_status' => 'offline'])->save();
        $this->postJson(self::URL, ['type' => 'video', 'exclude' => [$this->profileKey($host)]])->assertConflict()->assertJsonPath('exhausted', false);
    }

    public function test_confirm_mode_with_a_valid_token_returns_the_same_host_and_a_fresh_token(): void
    {
        $boy = $this->boy(500);
        $host = $this->girl();
        $this->actingAs($boy);

        $picked = $this->postJson(self::URL, ['type' => 'video'])->assertOk()->json('data.match');
        $this->assertNotEmpty($picked['match_token']);

        $response = $this->postJson(self::URL, ['type' => 'video', 'match_token' => $picked['match_token'], 'exclude' => [$picked['profile_key']]])
            ->assertOk()->assertJsonPath('data.orbit', [])->assertJsonPath('data.match.coins_per_minute', 40)->assertJsonPath('data.balance', 500);
        $this->assertSame($host->id, $this->idOfKey($response->json('data.match.profile_key')));
        $this->assertNotSame($picked['match_token'], $response->json('data.match.match_token'));

        // The fresh token confirms again (a paused countdown).
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $response->json('data.match.match_token')])->assertOk();
    }

    public function test_a_confirm_keeps_the_original_expiry_and_pick_mode_issues_a_fresh_one(): void
    {
        $boy = $this->boy(500);
        $host = $this->girl();
        $this->actingAs($boy);

        $start = now()->getTimestamp();
        $picked = $this->postJson(self::URL, ['type' => 'video'])->assertOk()->json('data.match.match_token');
        $this->assertSame($start + 600, $this->expiryOf($picked));

        Carbon::setTestNow(now()->addMinutes(5));
        $host->forceFill(['last_seen_at' => now()])->save();
        $confirmed = $this->postJson(self::URL, ['type' => 'video', 'match_token' => $picked])->assertOk()->json('data.match.match_token');
        $this->assertSame($start + 600, $this->expiryOf($confirmed), 'Confirm must not extend the match.');

        // A new pick later is a new match with a new expiry.
        $repicked = $this->postJson(self::URL, ['type' => 'video'])->assertOk()->json('data.match.match_token');
        $this->assertSame($start + 300 + 600, $this->expiryOf($repicked));

        // 11 minutes after the match: the token from the confirm is refused although it is only 6 minutes old.
        Carbon::setTestNow(Carbon::createFromTimestamp($start)->addMinutes(11));
        $host->forceFill(['last_seen_at' => now()])->save();
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $confirmed])
            ->assertConflict()->assertJsonPath('code', 'matched_host_unavailable');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $picked])->assertConflict();
        Carbon::setTestNow();
    }

    public function test_confirm_mode_rejects_a_raw_profile_key(): void
    {
        $host = $this->girl();

        $this->actingAs($this->boy(500))->postJson(self::URL, ['type' => 'video', 'profile_key' => $this->profileKey($host)])
            ->assertUnprocessable()->assertJsonValidationErrors('profile_key');
    }

    public function test_confirm_mode_refuses_foreign_expired_tampered_and_mismatched_tokens(): void
    {
        $boy = $this->boy(500);
        $other = $this->boy(500);
        $host = $this->girl();
        $token = $this->tokenFor($boy, $host, 'video');
        $this->actingAs($boy);
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $token])->assertOk();

        $refused = fn (string $type, string $value) => $this->postJson(self::URL, ['type' => $type, 'match_token' => $value])
            ->assertConflict()->assertJsonPath('code', 'matched_host_unavailable');

        // Another boy's token.
        $refused('video', $this->tokenFor($other, $host, 'video'));
        $this->actingAs($other);
        $refused('video', $token);
        $this->actingAs($boy);

        // Type mismatch.
        $refused('audio', $token);

        // Tampered and garbage.
        $refused('video', substr($token, 0, -4).'AAAA');
        $refused('video', 'AAAA-garbage_token');
        $refused('video', Crypt::encryptString('not json'));
        $refused('video', Crypt::encryptString(json_encode(['c' => $boy->id, 'h' => 'x', 't' => 'video', 'e' => now()->getTimestamp() + 60])));

        // Expired (valid for 10 minutes).
        $fresh = $this->tokenFor($boy, $host, 'video');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $fresh])->assertOk();
        Carbon::setTestNow(now()->addMinutes(11));
        $host->forceFill(['last_seen_at' => now()])->save();
        $refused('video', $fresh);
        Carbon::setTestNow();
    }

    public function test_confirm_mode_errors_when_the_host_became_unavailable_or_the_caller_is_poor(): void
    {
        $boy = $this->boy(500);
        $host = $this->girl();
        $busy = $this->girl();
        $busyToken = $this->tokenFor($boy, $busy, 'video');
        $offlineToken = $this->tokenFor($boy, $host, 'video');
        $this->actingAs($this->boy(500))->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $busy->id, 'idempotency_key' => 'other-key-000001'])->assertCreated();

        $this->actingAs($boy);
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $busyToken])->assertConflict()->assertJsonPath('code', 'matched_host_unavailable');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $this->tokenFor($boy, $this->boy(), 'video')])->assertConflict()->assertJsonPath('code', 'matched_host_unavailable');
        $host->forceFill(['presence_status' => 'offline'])->save();
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $offlineToken])->assertConflict()->assertJsonPath('code', 'matched_host_unavailable');

        // Too poor for the matched host's minute.
        $paid = $this->girl();
        $poor = $this->boy(25);
        $this->actingAs($poor)->postJson(self::URL, ['type' => 'video', 'match_token' => $this->tokenFor($poor, $paid, 'video')])
            ->assertUnprocessable()->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 25);
        $this->postJson(self::URL, ['type' => 'audio', 'match_token' => $this->tokenFor($poor, $paid, 'audio')])->assertOk();
    }

    public function test_a_paid_host_on_an_inactive_plan_is_never_matched(): void
    {
        $plan = HostCallPlan::query()->create([
            'name' => 'Retired', 'slug' => 'retired', 'audio_coins_per_minute' => 10, 'video_coins_per_minute' => 20,
            'chat_message_limit' => 5, 'chat_coins_per_package' => 10, 'commission_percentage' => 30, 'is_active' => false, 'is_default' => false, 'sort_order' => 99,
        ]);
        $inactive = $this->girl(true, ['host_call_plan_id' => $plan->id]);
        $boy = $this->boy(500);
        $this->actingAs($boy);

        $this->postJson(self::URL, ['type' => 'video'])->assertConflict()->assertJsonPath('code', 'no_hosts_available');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $this->tokenFor($boy, $inactive, 'video')])
            ->assertConflict()->assertJsonPath('code', 'matched_host_unavailable');
    }

    public function test_only_boys_in_the_app_may_match_and_the_route_is_throttled(): void
    {
        $this->girl();
        $this->actingAs($this->boy(500));
        $this->postJson(self::URL, ['type' => 'video'])->assertOk();

        $this->actAsAppClient = false;
        $this->app['auth']->forgetGuards();
        $web = $this->boy(500)->fresh();
        $this->actingAs($web)->withHeaders(['X-Client-Platform' => 'android'])->postJson(self::URL, ['type' => 'video'])
            ->assertForbidden()->assertJsonPath('code', 'calls_app_only');

        $this->actAsAppClient = true;
        $this->app['auth']->forgetGuards();
        $boy = $this->boy(500);
        $this->actingAs($boy);
        $last = null;
        for ($i = 0; $i < 31; $i++) {
            $last = $this->postJson(self::URL, ['type' => 'video', 'exclude' => []]);
            if ($i < 30) {
                $last->assertOk();
            }
        }
        $last->assertTooManyRequests();
    }

    public function test_matching_writes_nothing_and_broadcasts_nothing(): void
    {
        $boy = $this->boy(500);
        $this->girl();
        $this->girl(false);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($boy);
        $body = $this->postJson(self::URL, ['type' => 'video'])->assertOk()->assertJsonMissingPath('toast');
        $this->postJson(self::URL, ['type' => 'video', 'match_token' => $body->json('data.match.match_token')])->assertOk()->assertJsonMissingPath('toast');

        $this->assertSame(0, CallSession::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(500, $this->coinBalance($boy));
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_the_rate_is_the_one_a_call_to_the_matched_host_is_created_with(): void
    {
        $boy = $this->boy(500);
        $this->girl();

        $this->actingAs($boy);
        foreach (['video' => 40, 'audio' => 20] as $type => $rate) {
            $match = $this->postJson(self::URL, ['type' => $type])->assertOk()->json('data.match');
            $this->assertSame($rate, $match['coins_per_minute']);

            $call = $this->postJson('/api/v1/calls', [
                'type' => $type, 'random' => true, 'profile_key' => $match['profile_key'], 'idempotency_key' => 'call-key-'.$type.'-0001',
            ])->assertCreated();
            $this->assertSame($match['coins_per_minute'], $call->json('data.call.rate_coins_per_minute'));
            $this->assertSame($this->idOfKey($match['profile_key']), $call->json('data.call.peer.id'));
            $this->postJson('/api/v1/calls/'.$call->json('data.call.id').'/cancel')->assertOk();
        }
    }

    public function test_orbit_has_at_most_eight_eligible_photos_and_never_the_match(): void
    {
        $boy = $this->boy(500);
        $eligible = [];
        for ($i = 0; $i < 12; $i++) {
            $eligible[] = $this->girl($i % 2 === 0)->id;
        }
        $ineligible = $this->girl(true, ['presence_status' => 'offline']);

        $this->actingAs($boy);
        $data = $this->postJson(self::URL, ['type' => 'video'])->assertOk()->json('data');
        $matchId = $this->idOfKey($data['match']['profile_key']);

        $this->assertCount(8, $data['orbit']);
        $ids = [];
        foreach ($data['orbit'] as $entry) {
            $this->assertSame(['photo'], array_keys($entry));
            $this->assertSame(1, preg_match('#/random-call-profiles/([A-Za-z0-9_-]+)/photo\?#', (string) $entry['photo'], $m));
            $ids[] = $this->idOfKey($m[1]);
        }
        $this->assertNotContains($matchId, $ids);
        $this->assertNotContains($ineligible->id, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
        foreach ($ids as $id) {
            $this->assertContains($id, $eligible);
        }
        $this->assertStringContainsString('mode=video', (string) $data['match']['photo']);
        $this->assertSame('online', $data['match']['presence']);
    }

    /** A match token as the server issues it, for hosts pick mode would not return. */
    private function tokenFor(User $caller, User $host, string $type): string
    {
        return Crypt::encryptString(json_encode(['c' => $caller->id, 'h' => $host->id, 't' => $type, 'e' => now()->getTimestamp() + 600]));
    }

    private function expiryOf(string $token): int
    {
        return (int) json_decode(Crypt::decryptString($token), true)['e'];
    }

    private function idOfKey(string $key): int
    {
        $encoded = strtr($key, '-_', '+/');

        return (int) Crypt::decryptString($encoded.str_repeat('=', (4 - strlen($encoded) % 4) % 4));
    }
}
