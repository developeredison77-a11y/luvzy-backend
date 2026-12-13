<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Calls\GiftAmountPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * The maximum gift (default 1000, admin-editable): one cap for every gift and gift request, packages included, in both
 * directions. The 50-coin minimum, the reserve and the daily caps stay as they were.
 */
final class CallGiftManualMaxTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const KEY = 'gift-key-0000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        // The real default, not the permissive value the shared fixtures use.
        config(['call_gifts.manual_max_coins' => 1000]);
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function ongoing(int $coins = 1140): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl)];
    }

    private function send(User $as, CallSession $call, mixed $coins, string $key = self::KEY)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gifts", ['coins' => $coins, 'idempotency_key' => $key]);
    }

    private function ask(User $as, CallSession $call, mixed $coins)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['coins' => $coins]);
    }

    private function setManualMax(int $coins): void
    {
        $admin = AdminUser::query()->create(['name' => 'Ops', 'email' => 'ops'.$coins.'@example.test', 'password' => bcrypt('secret-secret-1')]);
        app(CoinRevenueSettingsService::class)->record(GiftAmountPolicy::KEY_MANUAL_MAX, 'call_gifts', $coins, 'integer', now()->subSecond(), true, $admin->id, 'Test change');
    }

    public function test_the_shipped_default_maximum_is_1000(): void
    {
        // The repository default, read without the test override from setUp.
        $this->assertSame(1000, (require base_path('config/call_gifts.php'))['manual_max_coins']);
        $this->assertSame(1000, app(GiftAmountPolicy::class)->manualMax());
    }

    public function test_the_default_maximum_accepts_1000_and_refuses_1001(): void
    {
        [$boy, , $call] = $this->ongoing();

        $this->send($boy, $call, 49)->assertStatus(422)->assertJsonPath('min_coins', 50);
        $this->send($boy, $call, 1001)->assertStatus(422)
            ->assertJsonPath('manual_max', 1000)->assertJsonPath('errors.coins.0', 'A gift can be at most 1000 coins.');
        $this->send($boy, $call, 1000)->assertOk();
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame(100, $this->coinBalance($boy));
    }

    public function test_quick_pick_packages_and_typed_amounts_are_allowed_under_the_default(): void
    {
        [$boy, , $call] = $this->ongoing(1140);

        $this->send($boy, $call, 100, 'gift-key-0000001')->assertOk();
        $this->send($boy, $call, 300, 'gift-key-0000002')->assertOk();
        $this->send($boy, $call, 500, 'gift-key-0000003')->assertOk();
        $this->assertSame(3, CallGift::query()->count());
    }

    public function test_changing_the_admin_setting_changes_enforcement_at_once(): void
    {
        [$boy, , $call] = $this->ongoing();

        $this->setManualMax(80);
        $this->send($boy, $call, 80)->assertOk();
        $this->send($boy, $call, 81, 'gift-key-0000002')->assertStatus(422)->assertJsonPath('manual_max', 80);

        $this->setManualMax(500);
        $this->send($boy, $call, 500, 'gift-key-0000003')->assertOk();
        $this->send($boy, $call, 501, 'gift-key-0000004')->assertStatus(422)->assertJsonPath('manual_max', 500);
    }

    public function test_a_lower_maximum_hides_and_refuses_packages_above_it(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->setManualMax(300);

        $caller = $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->json('data.call.gift_options');
        $this->assertSame([100, 300], $caller['packages']);
        $this->assertSame(300, $caller['manual_max']);
        $host = $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->json('data.call.gift_options');
        $this->assertSame([100, 300], $host['packages']);
        $this->assertSame(300, $host['max_coins']);

        $this->send($boy, $call, 500)->assertStatus(422)->assertJsonPath('manual_max', 300)->assertJsonPath('packages', [100, 300]);
        $this->ask($girl, $call, 500)->assertStatus(422)->assertJsonPath('manual_max', 300);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(0, CallGiftRequest::query()->count());

        $this->send($boy, $call, 300)->assertOk();
    }

    /** @return array<string, array{mixed}> */
    public static function malformedAmounts(): array
    {
        return [
            'negative' => [-50],
            'zero' => [0],
            'one' => [1],
            'float' => [50.5],
            'numeric string' => ['50'],
            'text' => ['fifty'],
            'array' => [[50]],
            'null' => [null],
            'overflow' => [PHP_INT_MAX],
            'huge' => [10000000],
        ];
    }

    /** @dataProvider malformedAmounts */
    #[DataProvider('malformedAmounts')]
    public function test_malformed_amounts_are_refused_with_422_and_never_charged(mixed $amount): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $balance = $this->coinBalance($boy);

        $this->send($boy, $call, $amount)->assertStatus(422);
        $this->ask($girl, $call, $amount)->assertStatus(422);
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(0, CallGiftRequest::query()->count());
    }

    public function test_a_raw_json_float_like_50_point_0_is_refused_everywhere(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $raw = fn (User $as, string $uri, string $body) => $this->actingAs($as)->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);

        $raw($boy, "/api/v1/calls/{$call->id}/gifts", '{"coins":50.0,"idempotency_key":"gift-key-0000001"}')->assertStatus(422);
        $raw($girl, "/api/v1/calls/{$call->id}/gift-requests", '{"coins":50.0}')->assertStatus(422);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(0, CallGiftRequest::query()->count());
    }

    public function test_requests_follow_the_same_limit(): void
    {
        [, $girl, $call] = $this->ongoing();

        $this->ask($girl, $call, 1001)->assertStatus(422)->assertJsonPath('manual_max', 1000);
        $this->ask($girl, $call, 49)->assertStatus(422);
        $this->ask($girl, $call, 1000)->assertOk();
        $this->assertSame(1, CallGiftRequest::query()->count());

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests/".CallGiftRequest::query()->value('id').'/cancel')->assertOk();
        $this->travel(21)->seconds();
        $this->ask($girl, $call, 300)->assertOk();
    }

    public function test_a_request_made_under_an_older_higher_maximum_is_refused_at_accept(): void
    {
        $this->setManualMax(500);
        [$boy, $girl, $call] = $this->ongoing();
        $requestId = $this->ask($girl, $call, 500)->assertOk()->json('data.gift_request.id') ?? CallGiftRequest::query()->value('id');
        $this->travel(2)->seconds();

        // The admin lowers the maximum while the request is on screen.
        $this->setManualMax(300);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$requestId}/accept", ['idempotency_key' => self::KEY])
            ->assertStatus(422)->assertJsonPath('manual_max', 300);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(CallGiftRequest::STATUS_PENDING, CallGiftRequest::query()->findOrFail($requestId)->status);

        // A different amount within the limit is still accepted on the same request.
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$requestId}/accept", ['coins' => 300, 'idempotency_key' => 'gift-key-0000002'])->assertOk();
        $this->assertSame(1, CallGift::query()->count());
    }

    public function test_an_accepted_request_for_a_package_amount_still_works(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->ask($girl, $call, 100)->assertOk();
        $requestId = CallGiftRequest::query()->value('id');
        $this->travel(2)->seconds();

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$requestId}/accept", ['idempotency_key' => self::KEY])->assertOk();
        $this->assertSame(100, (int) CallGift::query()->value('coins'));
    }

    public function test_a_replayed_send_with_the_same_key_stays_idempotent(): void
    {
        [$boy, , $call] = $this->ongoing();

        $first = $this->send($boy, $call, 50)->assertOk()->json('data.gift.id');
        $balance = $this->coinBalance($boy);
        $this->assertSame($first, $this->send($boy, $call, 50)->assertOk()->json('data.gift.id'));
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame(1, CallGift::query()->count());

        // The same key with another amount is still the existing 422 key-reuse answer, not a second gift.
        $this->send($boy, $call, 100)->assertStatus(422);
        $this->assertSame(1, CallGift::query()->count());
    }

    public function test_the_payload_exposes_the_effective_maximum_to_both_sides(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->setManualMax(60);

        $this->assertSame(60, $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->json('data.call.gift_options.manual_max'));
        $host = $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->json('data.call.gift_options');
        $this->assertSame(60, $host['manual_max']);
        $this->assertSame(60, $host['max_coins']);
        $this->assertSame([], $host['packages']);
    }

    public function test_the_minimum_reserve_and_daily_caps_are_untouched(): void
    {
        [$boy, , $call] = $this->ongoing(150);

        // Balance 110 after minute 1 with a 100 reserve: even a package (100) leaves too little.
        $this->send($boy, $call, 100)->assertStatus(422)->assertJsonPath('max_sendable', 10);
    }
}
