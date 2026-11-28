<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\HostCallPricingService;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The profile page (GET /home/profiles/{member}) says how the member can be reached, like the Explore cards. */
final class MemberProfileContactTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_paid_host_profile_has_the_same_contact_options_and_rates_as_her_explore_card(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['is_paid_host' => true, 'host_call_plan_id' => $plan->id]);
        $pricing = app(HostCallPricingService::class);

        $profile = $this->actingAs($boy)->getJson('/api/v1/home/profiles/'.$girl->handle())->assertOk();
        $profile->assertJsonPath('data.name', 'Meera')
            ->assertJsonPath('data.available_actions', ['video', 'audio', 'chat'])
            ->assertJsonPath('data.video_coins_per_minute', $pricing->getVideoRate($girl))
            ->assertJsonPath('data.audio_coins_per_minute', $pricing->getAudioRate($girl))
            ->assertJsonPath('data.host_call_plan.id', $plan->id)
            ->assertJsonPath('liked', false)
            ->assertJsonPath('interest_sent', false);
        $this->assertSame(40, $profile->json('data.video_coins_per_minute'));

        $card = collect($this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->json('data'))->firstWhere('id', $girl->id);
        foreach (['available_actions', 'video_coins_per_minute', 'audio_coins_per_minute', 'host_call_plan'] as $key) {
            $this->assertSame($card[$key], $profile->json('data.'.$key), $key);
        }
    }

    public function test_switched_off_contact_options_are_left_out_and_a_member_who_is_not_a_paid_host_has_no_rates(): void
    {
        $girl = $this->member('girl', 'Meera');
        $boy = $this->member('boy', 'Arjun', ['video_call_enabled' => false, 'audio_call_enabled' => false]);

        $this->actingAs($girl)->getJson('/api/v1/home/profiles/'.$boy->handle())->assertOk()
            ->assertJsonPath('data.available_actions', ['chat'])
            ->assertJsonPath('data.video_coins_per_minute', 0)
            ->assertJsonPath('data.audio_coins_per_minute', 0)
            ->assertJsonPath('data.host_call_plan', null);
    }

    public function test_a_paid_host_without_a_calling_plan_is_hidden_and_bad_paid_host_data_does_not_break_a_profile(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['is_paid_host' => true, 'host_call_plan_id' => null]);
        // As on Explore: she is not listed, so her profile is not found (instead of failing on her missing rates).
        $this->actingAs($boy)->getJson('/api/v1/home/profiles/'.$girl->handle())->assertNotFound();

        // A boy wrongly flagged as a paid host (with a plan) has no host pricing: his profile still opens, without call options.
        $this->seed(HostCallPlanSeeder::class);
        $boy->forceFill(['is_paid_host' => true, 'host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')])->save();
        $viewer = $this->member('girl', 'Diya');
        $this->actingAs($viewer)->getJson('/api/v1/home/profiles/'.$boy->handle())->assertOk()
            ->assertJsonPath('data.name', 'Arjun')
            ->assertJsonPath('data.available_actions', ['chat'])
            ->assertJsonPath('data.video_coins_per_minute', 0)
            ->assertJsonPath('data.host_call_plan', null);
    }

    /** @param  array<string, mixed>  $extra */
    private function member(string $type, string $name, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'chat_enabled' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }
}
