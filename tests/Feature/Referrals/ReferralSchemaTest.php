<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ReferralSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_exist(): void
    {
        foreach (['referral_settings', 'referral_codes', 'referrals', 'referral_rewards', 'referral_events', 'user_risk_signals'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_settings_row_is_seeded_with_defaults(): void
    {
        $this->assertSame(1, ReferralSetting::query()->count());
        $setting = ReferralSetting::current();

        $this->assertSame(1, $setting->id);
        $this->assertTrue($setting->rewards_enabled);
        $this->assertSame(50000, $setting->threshold_minor);
        $this->assertSame(500, $setting->reward_coins);
        $this->assertSame(20, $setting->monthly_cap);
        $this->assertNull($setting->lifetime_cap);
        $this->assertTrue($setting->hold_on_strong_risk);
    }

    public function test_code_is_unique_per_user_and_globally(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $this->makeCode($a, 'ABCD1234');

        $this->expectUnique(fn () => $this->makeCode($a, 'WXYZ5678'));
        $this->expectUnique(fn () => $this->makeCode($b, 'ABCD1234'));
        $this->makeCode($b, 'WXYZ5678');
        $this->assertSame(2, ReferralCode::query()->count());
    }

    public function test_referred_user_can_be_referred_only_once(): void
    {
        [$a, $b, $c] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
        $codeA = $this->makeCode($a, 'AAAAAAAA');
        $codeB = $this->makeCode($b, 'BBBBBBBB');

        $this->makeReferral($codeA, $a, $c);
        $this->expectUnique(fn () => $this->makeReferral($codeB, $b, $c));
        $this->assertSame(1, Referral::query()->count());
    }

    public function test_one_reward_per_referral(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $referral = $this->makeReferral($this->makeCode($a, 'AAAAAAAA'), $a, $b);

        $this->makeReward($referral, $a);
        $this->expectUnique(fn () => $this->makeReward($referral, $a));
        $this->assertSame(1, ReferralReward::query()->count());
    }

    public function test_user_id_columns_are_not_mass_assignable(): void
    {
        foreach ([[new Referral, ['referrer_user_id' => 9]], [new Referral, ['referred_user_id' => 8]], [new ReferralReward, ['referrer_user_id' => 9]], [new ReferralCode, ['user_id' => 9]]] as [$model, $attributes]) {
            try {
                $model->fill($attributes);
                $this->assertNull($model->getAttribute(array_key_first($attributes)));
            } catch (MassAssignmentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rewards_have_a_play_qualified_flag_defaulting_to_false(): void
    {
        $this->assertTrue(Schema::hasColumn('referral_rewards', 'play_qualified'));
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $referral = $this->makeReferral($this->makeCode($a, 'AAAAAAAA'), $a, $b);
        DB::table('referral_rewards')->insert([
            'referral_id' => $referral->id, 'referrer_user_id' => $a->id, 'coins' => 500, 'threshold_minor' => 50000,
            'qualifying_minor' => 50000, 'status' => ReferralReward::PENDING_REVIEW, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(ReferralReward::query()->sole()->play_qualified);
    }

    public function test_referral_defaults(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $referral = $this->makeReferral($this->makeCode($a, 'AAAAAAAA'), $a, $b)->refresh();

        $this->assertSame(Referral::PENDING, $referral->status);
        $this->assertSame(0, $referral->qualifying_minor);
        $this->assertSame(Referral::RISK_NONE, $referral->risk_level);
        $this->assertFalse($referral->suspicious);
    }

    private function makeCode(User $user, string $code): ReferralCode
    {
        $model = (new ReferralCode)->forceFill(['user_id' => $user->id, 'code' => $code, 'is_active' => true]);
        $model->save();

        return $model;
    }

    private function makeReferral(ReferralCode $code, User $referrer, User $referred): Referral
    {
        $model = (new Referral)->forceFill([
            'referral_code_id' => $code->id, 'referrer_user_id' => $referrer->id, 'referred_user_id' => $referred->id,
            'referrer_account_type' => 'boy', 'referred_account_type' => 'boy', 'source' => Referral::SOURCE_APP,
        ]);
        $model->save();

        return $model;
    }

    private function makeReward(Referral $referral, User $referrer): ReferralReward
    {
        $model = (new ReferralReward)->forceFill([
            'referral_id' => $referral->id, 'referrer_user_id' => $referrer->id, 'coins' => 500,
            'threshold_minor' => 50000, 'qualifying_minor' => 50000, 'status' => ReferralReward::PENDING_REVIEW,
        ]);
        $model->save();

        return $model;
    }

    private function expectUnique(callable $callback): void
    {
        try {
            DB::transaction($callback);
            $this->fail('Expected a unique constraint violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }
    }
}
