<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralReward;
use App\Models\User;
use App\Services\Referrals\ReferralCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class ReferralMemberApiTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['referrals.share_base_url' => 'https://luvzy.test']);
    }

    /** A friend referred by $boy, with optional reward state. */
    private function friend(User $boy, string $name, int $qualifying = 0, ?string $rewardStatus = null, array $referral = []): Referral
    {
        $code = app(ReferralCodeService::class)->codeFor($boy);
        $friend = $this->boy(0, ['name' => $name, 'phone_number' => '+9199'.random_int(10000000, 99999999)]);
        $row = new Referral;
        $row->forceFill([
            'referral_code_id' => $code->id,
            'referrer_user_id' => $boy->id,
            'referred_user_id' => $friend->id,
            'referrer_account_type' => 'boy',
            'referred_account_type' => 'boy',
            'source' => 'app',
            'status' => $rewardStatus === null ? 'pending' : 'qualified',
            'qualifying_minor' => $qualifying,
            'retained_minor' => $qualifying,
        ] + $referral)->save();

        if ($rewardStatus !== null) {
            $reward = new ReferralReward;
            $reward->forceFill([
                'referral_id' => $row->id,
                'referrer_user_id' => $boy->id,
                'coins' => 500,
                'threshold_minor' => 50000,
                'qualifying_minor' => $qualifying,
                'status' => $rewardStatus,
                'credited_at' => $rewardStatus === 'pending_review' ? null : now(),
                'reversed_units' => $rewardStatus === 'reversed' ? 300 : 0,
                'reversal_shortfall' => $rewardStatus === 'reversed' ? 200 : 0,
            ])->save();
        }

        return $row;
    }

    public function test_shape_and_code_is_created_once_and_stable(): void
    {
        $boy = $this->boy();

        $first = $this->actingAs($boy)->getJson('/api/v1/referrals')->assertOk()
            ->assertJsonStructure([
                'code', 'share_url', 'qr' => ['size', 'rows'],
                'program' => ['threshold_minor', 'reward_coins', 'currency'],
                'totals' => ['invited', 'qualified', 'coins_earned'],
                'referrals' => ['data', 'current_page', 'last_page', 'per_page', 'total'],
                'rewards',
            ])
            ->assertJsonPath('program', ['threshold_minor' => 50000, 'reward_coins' => 500, 'currency' => 'INR'])
            ->assertJsonPath('totals', ['invited' => 0, 'qualified' => 0, 'coins_earned' => 0])
            ->assertJsonPath('referrals.per_page', 20)
            ->assertJsonPath('rewards', []);

        $code = $first->json('code');
        $this->assertMatchesRegularExpression('/\A[0-9A-HJKMNP-TV-Z]{8}\z/', $code);
        $this->assertSame("https://luvzy.test/register?ref={$code}", $first->json('share_url'));

        $this->actingAs($boy)->getJson('/api/v1/referrals')->assertJsonPath('code', $code);
        $this->assertSame(1, ReferralCode::query()->where('user_id', $boy->id)->count());
    }

    public function test_qr_matrix_is_square_binary_and_has_finder_patterns(): void
    {
        $qr = $this->actingAs($this->boy())->getJson('/api/v1/referrals')->assertOk()->json('qr');

        $this->assertGreaterThanOrEqual(21, $qr['size']);
        $this->assertCount($qr['size'], $qr['rows']);
        foreach ($qr['rows'] as $row) {
            $this->assertMatchesRegularExpression('/\A[01]{'.$qr['size'].'}\z/', $row);
        }
        // Top-left finder pattern starts with seven dark modules.
        $this->assertStringStartsWith('1111111', $qr['rows'][0]);
        $this->assertStringEndsWith('1111111', $qr['rows'][0]);
    }

    public function test_progress_is_capped_names_are_masked_and_statuses_map(): void
    {
        $boy = $this->boy();
        $this->friend($boy, 'Arjun Kumar', 20000);
        $this->friend($boy, 'Rahul Mehta Singh', 70000, 'credited');
        $this->friend($boy, 'Vik', 50000, 'pending_review');
        $this->friend($boy, 'Sam Lee', 50000, 'voided');
        $this->friend($boy, 'Tom Hill', 50000, 'reversed');

        $res = $this->actingAs($boy)->getJson('/api/v1/referrals')->assertOk();

        $res->assertJsonPath('totals.invited', 5)->assertJsonPath('totals.qualified', 1);
        // credited 500 + reversed 500 - reversed_units 300.
        $res->assertJsonPath('totals.coins_earned', 700);

        $byName = collect($res->json('referrals.data'))->keyBy('name');
        $this->assertSame(20000, $byName['Arjun K.']['spent_minor']);
        $this->assertSame(40, $byName['Arjun K.']['progress_percent']);
        $this->assertSame('in_progress', $byName['Arjun K.']['status']);
        $this->assertSame(50000, $byName['Rahul S.']['spent_minor']);
        $this->assertSame(100, $byName['Rahul S.']['progress_percent']);
        $this->assertSame('reward_earned', $byName['Rahul S.']['status']);
        $this->assertSame('under_review', $byName['Vik']['status']);
        $this->assertSame('not_eligible', $byName['Sam L.']['status']);
        $this->assertSame('reversed', $byName['Tom H.']['status']);

        $this->assertCount(4, $res->json('rewards'));
        $this->assertSame(['id', 'referral_id', 'name', 'coins', 'status', 'at'], array_keys($res->json('rewards.0')));
        $this->assertStringNotContainsString('+9199', $res->getContent());
        $this->assertStringNotContainsString('Kumar', $res->getContent());
        $this->assertStringNotContainsString('Mehta', $res->getContent());
    }

    public function test_only_own_referrals_are_listed_and_pagination_works(): void
    {
        $boy = $this->boy();
        $other = $this->boy();
        for ($i = 0; $i < 22; $i++) {
            $this->friend($boy, "Friend{$i} Test");
        }
        $this->friend($other, 'Stranger Person');

        $page1 = $this->actingAs($boy)->getJson('/api/v1/referrals')->assertOk();
        $page1->assertJsonPath('referrals.total', 22)->assertJsonPath('referrals.last_page', 2);
        $this->assertCount(20, $page1->json('referrals.data'));
        $this->assertStringNotContainsString('Stranger', $page1->getContent());

        $page2 = $this->actingAs($boy)->getJson('/api/v1/referrals?page=2')->assertOk();
        $this->assertCount(2, $page2->json('referrals.data'));
        $page2->assertJsonPath('referrals.current_page', 2);

        $this->actingAs($boy)->getJson('/api/v1/referrals?page=0')->assertUnprocessable();
        $this->actingAs($boy)->getJson('/api/v1/referrals?page=501')->assertUnprocessable();
    }

    public function test_query_count_does_not_grow_with_referrals(): void
    {
        $boy = $this->boy();
        $this->friend($boy, 'One Person', 100, 'credited');
        $this->actingAs($boy)->getJson('/api/v1/referrals')->assertOk();

        for ($i = 0; $i < 8; $i++) {
            $this->friend($boy, "More{$i} Person", 100, 'credited');
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($boy)->getJson('/api/v1/referrals')->assertOk();
        $many = count(DB::getQueryLog());

        $solo = $this->boy();
        $this->friend($solo, 'One Person', 100, 'credited');
        $this->actingAs($solo)->getJson('/api/v1/referrals')->assertOk();
        DB::flushQueryLog();
        $this->actingAs($solo)->getJson('/api/v1/referrals')->assertOk();
        $this->assertSame(count(DB::getQueryLog()), $many);
    }

    public function test_girls_get_403_and_no_code_is_created(): void
    {
        $girl = $this->girl();

        $this->actingAs($girl)->getJson('/api/v1/referrals')->assertForbidden()
            ->assertJsonPath('message', __('errors.referrals.boys_only'));
        $this->assertSame(0, ReferralCode::query()->count());
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson('/api/v1/referrals')->assertUnauthorized();
    }

    public function test_reachable_on_both_surfaces_with_the_same_code(): void
    {
        $boy = $this->boy();

        $a = $this->actingAs($boy)->getJson('/api/v1/referrals')->assertOk()->json('code');
        $b = $this->actingAs($boy)->getJson('/api/mobile/v1/referrals')->assertOk()->json('code');

        $this->assertSame($a, $b);
        $this->assertSame('api.referrals.show', app('router')->getRoutes()->match(Request::create('/api/v1/referrals'))->getName());
    }

    public function test_it_is_rate_limited(): void
    {
        $boy = $this->boy();

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($boy)->getJson('/api/v1/referrals')->assertOk();
        }
        $this->actingAs($boy)->getJson('/api/v1/referrals')->assertStatus(429);
    }

    public function test_code_normalization(): void
    {
        $this->assertSame('ABCD0123', ReferralCodeService::normalize(' abcd-o12 3'));
        $this->assertSame('1111ABCD', ReferralCodeService::normalize('ILil abcd'));
        $this->assertNull(ReferralCodeService::normalize('ABCD012'));
        $this->assertNull(ReferralCodeService::normalize('ABCDU123'));
        $this->assertNull(ReferralCodeService::normalize(null));
    }
}
