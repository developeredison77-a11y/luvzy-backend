<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallGiftService;
use App\Services\Calls\CallPayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** GET /host/earnings/transactions?group=call: one row per call, reductions folded in. Video minute = 240 paise, audio = 120. */
final class HostEarningsGroupedTransactionsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        config(['agora.heartbeat_stale' => 100000]);
    }

    private function billedCall(User $boy, User $girl, string $type, string $key, int $seconds): CallSession
    {
        $call = $this->answeredCall($boy, $girl, $type, $key);
        while ($seconds > 0) {
            $step = min(15, $seconds);
            $this->travel($step)->seconds();
            $seconds -= $step;
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        }
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        return $call->fresh();
    }

    private function ledger(User $host, CallSession $call, string $type, string $direction, int $units, string $key): void
    {
        $wallet = WalletAccount::query()->where('user_id', $host->id)->where('asset_type', 'earnings')->firstOrFail();
        WalletLedgerEntry::query()->create([
            'wallet_account_id' => $wallet->id, 'direction' => $direction, 'units' => $units, 'balance_after' => 0,
            'idempotency_key' => $key, 'reference_type' => $type, 'reference_id' => (string) $call->id, 'reason' => 'test',
        ]);
    }

    private function rows(User $host, string $query = ''): array
    {
        return $this->actingAs($host)->getJson('/api/v1/host/earnings/transactions?group=call'.$query)->assertOk()->json('data');
    }

    public function test_a_multi_minute_call_is_one_row_with_total_earned(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->billedCall($boy, $girl, 'video', 'call-key-000001', 130);
        $minutes = WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->where('reference_id', (string) $call->id)->count();
        $this->assertGreaterThanOrEqual(2, $minutes);

        $data = $this->rows($girl);
        $this->assertSame(1, $data['total']);
        $row = $data['data'][0];
        $this->assertSame("call:{$call->id}", $row['transaction_id']);
        $this->assertSame("call:{$call->id}", $row['interaction_reference']);
        $this->assertSame('video', $row['type']);
        $this->assertSame($minutes, $row['minutes']);
        $this->assertSame($minutes * 240, $row['earned_paise']);
        $this->assertSame(0, $row['reduced_paise']);
        $this->assertSame($minutes * 240, $row['host_earnings']);
        $this->assertSame($minutes * 240, $row['finalized_amount']);
        $this->assertNull($row['refund_or_reversal_adjustment']);
        $this->assertSame(40, $row['coins_consumed']);
        $this->assertSame('finalized', $row['status']);
        $this->assertNotNull($row['duration_seconds']);
        $this->assertNotNull($row['last_activity_at']);
    }

    public function test_a_short_call_refund_is_folded_into_the_call_row(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $data = $this->rows($girl);
        $this->assertSame(1, $data['total']);
        $row = $data['data'][0];
        $this->assertSame(1, $row['minutes']);
        $this->assertSame(240, $row['earned_paise']);
        $this->assertSame(240, $row['reduced_paise']);
        $this->assertSame(0, $row['host_earnings']);
        $this->assertSame(-240, $row['refund_or_reversal_adjustment']);
        $this->assertSame(5, $row['duration_seconds']);
    }

    public function test_an_unstarted_minute_reversal_and_a_later_recovery_reduce_the_net(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->billedCall($boy, $girl, 'video', 'call-key-000001', 70);
        $earned = WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->where('reference_id', (string) $call->id)->sum('units');
        $this->ledger($girl, $call, 'call_earning_recovery', 'debit', 240, "call:{$call->id}:minute:99:earning:reversal");
        $this->ledger($girl, $call, 'call_earning_receivable_recovery', 'debit', 100, "call:{$call->id}:receivable:1");

        $row = $this->rows($girl)['data'][0];
        $this->assertSame((int) $earned, $row['earned_paise']);
        $this->assertSame(340, $row['reduced_paise']);
        $this->assertSame((int) $earned - 340, $row['host_earnings']);
        $this->assertSame(-340, $row['refund_or_reversal_adjustment']);
        $this->assertSame(1, $this->rows($girl)['total']);
    }

    public function test_a_gift_stays_a_separate_row_and_adjustments_are_unchanged(): void
    {
        $boy = $this->boy(440);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        app(CallGiftService::class)->send($boy, $call, $this->giftFor(300)->id, 'gift-key-0000001');
        $wallet = WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->firstOrFail();
        WalletLedgerEntry::query()->create([
            'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => 500, 'balance_after' => 0,
            'idempotency_key' => 'adj-1', 'reference_type' => 'admin_adjustment', 'reference_id' => 'audit', 'reason' => 'test',
        ]);

        $data = $this->rows($girl);
        $this->assertSame(3, $data['total']);
        $types = collect($data['data'])->pluck('type')->sort()->values()->all();
        $this->assertSame(['adjustment', 'gift', 'video'], $types);
        $gift = collect($data['data'])->firstWhere('type', 'gift');
        $this->assertSame(1800, $gift['host_earnings']);
        $this->assertSame("call:{$call->id}:gift:".explode(':gift:', $gift['interaction_reference'])[1], $gift['interaction_reference']);
        $this->assertSame(500, collect($data['data'])->firstWhere('type', 'adjustment')['finalized_amount']);
        $this->assertSame(1, $this->rows($girl, '&type=gift')['total']);
        $this->assertSame(1, $this->rows($girl, '&type=adjustment')['total']);
    }

    public function test_type_filters_pagination_and_ordering_use_grouped_rows(): void
    {
        $girl = $this->girl();
        $video = $this->billedCall($this->boy(1000), $girl, 'video', 'call-key-000001', 130);
        $audio = $this->billedCall($this->boy(1000), $girl, 'audio', 'call-key-000002', 70);
        // A late recovery on the older call must not move it above the newer one.
        $this->travel(60)->seconds();
        $this->ledger($girl, $video, 'call_earning_receivable_recovery', 'debit', 10, "call:{$video->id}:receivable:1");

        $all = $this->rows($girl);
        $this->assertSame(2, $all['total']);
        $this->assertSame(["call:{$audio->id}", "call:{$video->id}"], collect($all['data'])->pluck('transaction_id')->all());
        $this->assertSame(1, $this->rows($girl, '&type=video')['total']);
        $this->assertSame('video', $this->rows($girl, '&type=video')['data'][0]['type']);
        $this->assertSame(1, $this->rows($girl, '&type=audio')['total']);
        $this->assertSame(2, $this->rows($girl, '&type=call')['total']);
        $this->assertSame(0, $this->rows($girl, '&type=chat')['total']);
        $this->assertSame(0, $this->rows($girl, '&status=pending')['total']);

        $page = $this->rows($girl, '&per_page=1');
        $this->assertSame(2, $page['total']);
        $this->assertSame(2, $page['last_page']);
        $this->assertCount(1, $page['data']);
        $this->assertSame("call:{$video->id}", $this->rows($girl, '&per_page=1&page=2')['data'][0]['transaction_id']);
    }

    public function test_other_hosts_never_appear_and_the_default_response_is_unchanged(): void
    {
        $girl = $this->girl();
        $this->billedCall($this->boy(1000), $girl, 'video', 'call-key-000001', 70);

        $this->assertSame(0, $this->rows($this->girl())['total']);

        $plain = $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions')->assertOk()->json('data');
        $this->assertSame(WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count(), $plain['total']);
        $this->assertStringContainsString(':minute:', $plain['data'][0]['interaction_reference']);
        $this->assertArrayNotHasKey('minutes', $plain['data'][0]);
    }

    public function test_a_date_range_that_cuts_a_call_sums_only_the_entries_inside_it(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->billedCall($boy, $girl, 'video', 'call-key-000001', 130);
        $entries = WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->where('reference_id', (string) $call->id)->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(2, $entries->count());
        // Move the first minute entry to a day well before the others.
        WalletLedgerEntry::query()->whereKey($entries->first()->id)->update(['created_at' => now()->subDays(10)]);
        $today = now('Asia/Kolkata')->toDateString();

        $row = $this->rows($girl, "&date_from={$today}&date_to={$today}")['data'][0];
        $this->assertSame($entries->count() - 1, $row['minutes']);
        $this->assertSame(($entries->count() - 1) * 240, $row['earned_paise']);
        $this->assertSame(1, $this->rows($girl, '&date_from='.now()->subDays(20)->toDateString().'&date_to='.now()->subDays(5)->toDateString())['data'][0]['minutes']);
        $this->assertSame(0, $this->rows($girl, '&date_from='.now()->subDays(40)->toDateString().'&date_to='.now()->subDays(30)->toDateString())['total']);
    }

    public function test_a_chat_row_stays_its_own_row_in_grouped_mode(): void
    {
        $girl = $this->girl();
        $call = $this->answeredCall($this->boy(1000), $girl);
        $wallet = WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->firstOrFail();
        WalletLedgerEntry::query()->create([
            'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => 700, 'balance_after' => 0,
            'idempotency_key' => 'chat-1', 'reference_type' => 'chat_extension_earning', 'reference_id' => '999999', 'reason' => 'test',
        ]);

        $data = $this->rows($girl);
        $this->assertSame(2, $data['total']);
        $chat = collect($data['data'])->firstWhere('type', 'chat');
        $this->assertSame(700, $chat['host_earnings']);
        $this->assertArrayNotHasKey('minutes', $chat);
        $this->assertSame("call:{$call->id}", collect($data['data'])->firstWhere('type', 'video')['transaction_id']);
        $this->assertSame(1, $this->rows($girl, '&type=chat')['total']);
    }

    public function test_a_second_page_returns_the_remaining_grouped_rows(): void
    {
        $girl = $this->girl();
        $ids = [];
        foreach ([1, 2, 3] as $n) {
            $ids[] = "call:{$this->billedCall($this->boy(1000), $girl, 'audio', "call-key-00000{$n}", 70)->id}";
        }

        $p1 = $this->rows($girl, '&per_page=2');
        $p2 = $this->rows($girl, '&per_page=2&page=2');
        $this->assertSame(3, $p1['total']);
        $this->assertSame(2, $p1['last_page']);
        $this->assertCount(2, $p1['data']);
        $this->assertCount(1, $p2['data']);
        $this->assertEqualsCanonicalizing($ids, array_merge(collect($p1['data'])->pluck('transaction_id')->all(), collect($p2['data'])->pluck('transaction_id')->all()));
    }

    public function test_an_invalid_group_value_is_rejected(): void
    {
        $girl = $this->girl();
        $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions?group=bogus')->assertStatus(422);
    }

    public function test_the_duration_matches_the_call_history_rule_for_fractional_seconds(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        // Answered late in a second, ended early in a later one: whole-second timestamps give 9, the exact gap 8.2.
        $answered = $call->fresh()->answered_at;
        $call->forceFill([
            'answered_at' => $answered->setTime((int) $answered->format('H'), (int) $answered->format('i'), (int) $answered->format('s'), 900000),
            'ended_at' => $answered->addSeconds(9)->setTime((int) $answered->addSeconds(9)->format('H'), (int) $answered->addSeconds(9)->format('i'), (int) $answered->addSeconds(9)->format('s'), 100000),
            'funded_until' => $answered->addSeconds(60),
        ])->save();

        $row = $this->rows($girl)['data'][0];
        $this->assertSame(app(CallPayloadBuilder::class)->durationSeconds($call->fresh(), now()), $row['duration_seconds']);
        $this->assertSame(9, $row['duration_seconds']);
    }
}
