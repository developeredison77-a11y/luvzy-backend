<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserNotificationOverride;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\AutomaticNotificationPolicy;
use App\Services\Notifications\PolicyDecision;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AutomaticNotificationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private AutomaticNotificationPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(NotificationTemplateSeeder::class);
        $this->policy = app(AutomaticNotificationPolicy::class);
    }

    public function test_all_six_types_are_allowed_by_default_for_boys_and_girls(): void
    {
        foreach (['boy', 'girl'] as $type) {
            $member = $this->member($type);
            foreach (AutomaticNotificationKeys::all() as $key) {
                $this->assertTrue($this->policy->decide($member, $key)->allowed, $type.' '.$key);
            }
        }
    }

    public function test_master_off_denies_everything_even_with_an_enabling_override_and_restores_previous_settings(): void
    {
        $girl = $this->member('girl');
        $this->template('missed_call')->forceFill(['girls_enabled' => false])->save();
        $this->template('new_message')->forceFill(['enabled' => false])->save();
        UserNotificationOverride::query()->create(['user_id' => $girl->id, 'template_key' => 'missed_call', 'enabled' => true]);

        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        foreach (AutomaticNotificationKeys::all() as $key) {
            $decision = $this->policy->decide($girl, $key);
            if (AutomaticNotificationKeys::isEssential($key)) {
                $this->assertTrue($decision->allowed, $key.' is essential and ignores the master switch');

                continue;
            }
            $this->assertFalse($decision->allowed, $key);
            $this->assertSame(PolicyDecision::MASTER_OFF, $decision->reason, $key);
        }

        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => true])->save();
        // Per-type and per-audience state is exactly as before the master was toggled.
        $this->assertFalse($this->template('new_message')->enabled);
        $this->assertFalse($this->template('missed_call')->girls_enabled);
        $this->assertTrue($this->policy->decide($girl, 'missed_call')->allowed, 'the enabling override works again');
        $this->assertSame(PolicyDecision::TYPE_OFF, $this->policy->decide($girl, 'new_message')->reason);
        $this->assertTrue($this->policy->decide($girl, 'purchase_success')->allowed);
    }

    public function test_a_disabled_or_deleted_template_is_absolute_even_with_an_enabling_override(): void
    {
        $boy = $this->member('boy');
        foreach (['new_message', 'missed_call', 'purchase_success'] as $key) {
            UserNotificationOverride::query()->create(['user_id' => $boy->id, 'template_key' => $key, 'enabled' => true]);
        }
        $this->template('new_message')->forceFill(['enabled' => false])->save();
        $this->template('missed_call')->delete();

        foreach (['new_message', 'missed_call'] as $key) {
            $decision = $this->policy->decide($boy, $key);
            $this->assertFalse($decision->allowed, $key);
            $this->assertSame(PolicyDecision::TYPE_OFF, $decision->reason, $key);
        }
    }

    public function test_a_template_that_was_never_seeded_counts_as_enabled_for_everyone(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        NotificationTemplate::withTrashed()->forceDelete();
        AutomaticNotificationPolicy::flush();

        foreach (AutomaticNotificationKeys::all() as $key) {
            $this->assertTrue($this->policy->decide($boy, $key)->allowed, $key);
            $this->assertTrue($this->policy->decide($girl, $key)->allowed, $key);
        }
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        AutomaticNotificationPolicy::flush();
        $this->assertSame(PolicyDecision::MASTER_OFF, $this->policy->decide($girl, 'new_message')->reason);
    }

    public function test_boys_and_girls_flags_need_both_global_and_template_switch(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');

        $this->template('new_message')->forceFill(['boys_enabled' => false])->save();
        $this->assertSame(PolicyDecision::AUDIENCE_OFF, $this->policy->decide($boy, 'new_message')->reason);
        $this->assertTrue($this->policy->decide($girl, 'new_message')->allowed);

        $this->template('new_message')->forceFill(['boys_enabled' => true])->save();
        NotificationAutomaticSetting::current()->forceFill(['girls_enabled' => false])->save();
        $this->assertTrue($this->policy->decide($boy, 'new_message')->allowed);
        foreach (AutomaticNotificationKeys::all() as $key) {
            if (AutomaticNotificationKeys::isEssential($key)) {
                $this->assertTrue($this->policy->decide($girl, $key)->allowed, $key);

                continue;
            }
            $this->assertSame(PolicyDecision::AUDIENCE_OFF, $this->policy->decide($girl, $key)->reason, $key);
        }

        NotificationAutomaticSetting::current()->forceFill(['girls_enabled' => true, 'boys_enabled' => false])->save();
        $this->assertTrue($this->policy->decide($girl, 'missed_call')->allowed);
        $this->assertFalse($this->policy->decide($boy, 'missed_call')->allowed);
    }

    public function test_user_override_decides_over_the_audience_level_but_never_over_master_or_type(): void
    {
        $boy = $this->member('boy');
        $other = $this->member('boy');
        NotificationAutomaticSetting::current()->forceFill(['boys_enabled' => false])->save();

        UserNotificationOverride::query()->create(['user_id' => $boy->id, 'template_key' => 'new_message', 'enabled' => true]);
        $this->assertTrue($this->policy->decide($boy, 'new_message')->allowed, 'an override lifts a user-type off');
        $this->assertFalse($this->policy->decide($other, 'new_message')->allowed);

        NotificationAutomaticSetting::current()->forceFill(['boys_enabled' => true])->save();
        UserNotificationOverride::query()->where('user_id', $boy->id)->update(['enabled' => false]);
        $decision = $this->policy->decide($boy, 'new_message');
        $this->assertFalse($decision->allowed);
        $this->assertSame(PolicyDecision::USER_OVERRIDE, $decision->reason);
        $this->assertTrue($this->policy->decide($boy, 'purchase_success')->allowed, 'only the overridden type is affected');
        $this->assertTrue($this->policy->decide($other, 'new_message')->allowed);
    }

    public function test_the_members_own_switch_still_applies_last(): void
    {
        $girl = $this->member('girl');
        $girl->profile->forceFill(['notifications_enabled' => false])->save();

        $this->assertSame(PolicyDecision::USER_OPTED_OUT, $this->policy->decide($girl, 'missed_call')->reason);

        UserNotificationOverride::query()->create(['user_id' => $girl->id, 'template_key' => 'missed_call', 'enabled' => true]);
        $this->assertSame(PolicyDecision::USER_OPTED_OUT, $this->policy->decide($girl, 'missed_call')->reason);
    }

    public function test_effective_settings_show_each_type_with_the_override(): void
    {
        $boy = $this->member('boy');
        UserNotificationOverride::query()->create(['user_id' => $boy->id, 'template_key' => 'missed_call', 'enabled' => false]);

        $effective = $this->policy->effectiveFor($boy);

        $this->assertSame(AutomaticNotificationKeys::all(), array_keys($effective));
        $this->assertSame(['allowed' => false, 'reason' => 'user_override', 'override' => false], $effective['missed_call']);
        $this->assertSame(['allowed' => true, 'reason' => null, 'override' => null], $effective['new_message']);
    }

    public function test_admin_changes_show_immediately_despite_the_cache(): void
    {
        $girl = $this->member('girl');
        $this->assertTrue($this->policy->decide($girl, 'new_message')->allowed); // warms the cache

        $this->template('new_message')->forceFill(['enabled' => false])->save();

        $this->assertFalse($this->policy->decide($girl, 'new_message')->allowed);
    }

    private function template(string $key): NotificationTemplate
    {
        return NotificationTemplate::query()->where('key', $key)->firstOrFail();
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh(['profile']);
    }

    public function test_the_incoming_call_alert_is_essential_and_always_allowed_while_other_types_are_not(): void
    {
        $girl = $this->member('girl');
        $this->assertSame(['incoming_call'], AutomaticNotificationKeys::ESSENTIAL);
        $this->assertTrue(AutomaticNotificationKeys::isEssential('incoming_call'));
        $this->assertFalse(AutomaticNotificationKeys::isEssential('missed_call'));

        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false, 'girls_enabled' => false])->save();
        $this->template('incoming_call')->forceFill(['enabled' => false, 'girls_enabled' => false])->save();
        UserNotificationOverride::query()->create(['user_id' => $girl->id, 'template_key' => 'incoming_call', 'enabled' => false]);
        $girl->profile()->update(['notifications_enabled' => false]);

        $this->assertTrue($this->policy->decide($girl->fresh(), 'incoming_call')->allowed);
        $this->assertTrue($this->policy->decideBulk('incoming_call', 'girl')->allowed);
        $state = $this->policy->effectiveFor($girl->fresh())['incoming_call'];
        $this->assertTrue($state['allowed']);
        $this->assertNull($state['reason']);
        $this->assertFalse($this->policy->decide($girl->fresh(), 'missed_call')->allowed);
        $this->assertFalse($this->policy->decideBulk('missed_call', 'girl')->allowed);
    }
}
