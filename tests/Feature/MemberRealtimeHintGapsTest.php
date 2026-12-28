<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Wallet\EarningsHoldService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CompletesWithdrawals;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Status changes that boys (or the member herself) must see without a manual refresh send MemberPageUpdated hints. */
final class MemberRealtimeHintGapsTest extends TestCase
{
    use CallFixtures;
    use CompletesWithdrawals;
    use RefreshDatabase;

    /** Premium unlocks after ₹50,000 of completed withdrawals. */
    private const PREMIUM_UNLOCK_MINOR = 5_000_000;

    private const ADMIN_PASSWORD = 'correct-horse-battery-staple';

    private const HOST_TERMS_VERSION = '2026-12-28';

    private const AUDIENCE_RESOURCES = ['home', 'presence', 'profiles', 'profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'stories', 'spotlight'];

    private const PLAN_RESOURCES = ['profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'earnings', 'home'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(AdminAccessSeeder::class);
        $this->seed(HostCallPlanSeeder::class);
        $this->bootCallFixtures();
        RateLimiter::clear('host-terms-accept');
    }

    // ---------------------------------------------------------------- G3 account deletion

    public function test_closing_a_girl_account_tells_boys(): void
    {
        // Offline already, so the only audience hint is the account closing itself (an online girl also sends the
        // sign-out "went offline" hint, covered below).
        $girl = $this->girl(attributes: ['presence_status' => 'offline']);
        $token = $girl->createToken('luvzy-mobile')->plainTextToken;
        Event::fake([MemberPageUpdated::class]);

        $this->withToken($token)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertSuccessful();

        $this->assertAudienceHint('boy');
        $this->assertNoAudienceHint('girl');
    }

    public function test_closing_an_online_girl_account_also_records_her_going_offline(): void
    {
        $girl = $this->girl();
        $token = $girl->createToken('luvzy-mobile')->plainTextToken;
        Event::fake([MemberPageUpdated::class]);

        $this->withToken($token)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertSuccessful();

        $this->assertSame('offline', $girl->fresh()->presence_status);
        // Her presence history is personal data: erased with the account.
        $this->assertSame(0, DB::table('member_presence_changes')->where('user_id', $girl->id)->count());
        // The closing already told the boys; going offline must not repeat that hint.
        $this->assertAudienceHint('boy');
        $this->assertCount(1, Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole === 'boy'));
        $this->assertNoAudienceHint('girl');
    }

    public function test_a_boy_closing_his_account_tells_girls(): void
    {
        $boy = $this->boy();
        $boyToken = $boy->createToken('luvzy-mobile')->plainTextToken;
        Event::fake([MemberPageUpdated::class]);

        $this->withToken($boyToken)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertSuccessful();

        $this->assertAudienceHint('girl');
    }

    public function test_a_refused_account_closing_sends_no_audience_hint(): void
    {
        $girl = $this->girl();
        $boy = $this->boy(1000);
        $this->startVideoCall($boy, $girl);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($girl)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertUnprocessable();

        $this->assertAudienceHintNotSent();
    }

    // ---------------------------------------------------------------- G4 profile photo review

    public function test_photo_approval_tells_the_member_and_the_audience(): void
    {
        $girl = $this->pendingPhotoGirl();
        $this->login($this->superAdmin());
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/profile-image-reviews/'.$girl->id, ['decision' => 'approved', 'reason' => 'The photo is clear and allowed.'])->assertRedirect();

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->resources === ['profile', 'account'] && $e->audienceRole === null);
        $this->assertAudienceHint('boy');
    }

    public function test_photo_rejection_tells_only_the_member(): void
    {
        $girl = $this->pendingPhotoGirl();
        $this->login($this->superAdmin());
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/profile-image-reviews/'.$girl->id, ['decision' => 'rejected', 'reason' => 'The photo is not allowed here.'])->assertRedirect();

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->resources === ['profile', 'account']);
        $this->assertAudienceHintNotSent();
    }

    public function test_a_review_of_a_photo_that_is_not_pending_sends_nothing(): void
    {
        $girl = $this->girl();
        $this->login($this->superAdmin());
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/profile-image-reviews/'.$girl->id, ['decision' => 'approved', 'reason' => 'The photo is clear and allowed.']);

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    // ---------------------------------------------------------------- G5 automatic earnings hold / spending pause

    public function test_automatic_hold_pause_and_resume_tell_the_member_and_only_when_rows_changed(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $callId = $this->startVideoCall($boy, $girl)['call']['id'];
        CallSession::query()->whereKey($callId)->update(['coins_charged' => 40]);
        $purchase = (new CoinPurchase)->forceFill(['id' => 999, 'user_id' => $boy->id, 'dispute_status' => 'won']);
        $service = app(EarningsHoldService::class);
        Event::fake([MemberPageUpdated::class]);

        $this->assertSame([$girl->id], $service->holdHostsPaidBy($purchase, 'A payment that funded your earnings is under a chargeback.'));
        $this->assertOwnHint($girl->id, ['earnings']);

        $service->pauseBuyerSpending($purchase);
        $this->assertOwnHint($boy->id, ['wallet', 'chat']);

        $service->resumeBuyerSpendingIfClear($purchase);
        Event::assertDispatchedTimes(MemberPageUpdated::class, 3);
        $this->assertNull($boy->fresh()->coin_spending_paused_at);

        // Nothing changes on a repeat, so nothing is sent.
        Event::fake([MemberPageUpdated::class]);
        $this->assertSame([], $service->holdHostsPaidBy($purchase, 'A payment that funded your earnings is under a chargeback.'));
        $service->resumeBuyerSpendingIfClear($purchase);
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_a_second_pause_while_already_paused_sends_nothing(): void
    {
        $boy = $this->boy(1000);
        $purchase = (new CoinPurchase)->forceFill(['id' => 998, 'user_id' => $boy->id]);
        $service = app(EarningsHoldService::class);
        $service->pauseBuyerSpending($purchase);
        Event::fake([MemberPageUpdated::class]);

        $service->pauseBuyerSpending($purchase);

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    // ---------------------------------------------------------------- G6 plan changes

    public function test_a_member_plan_change_tells_her_and_boys_once(): void
    {
        $girl = $this->girl(attributes: ['host_call_plan_id' => $this->plan('friendly')->id, 'host_plan_selected_at' => now()->subDays(30)]);
        $this->withdrawal($girl, self::PREMIUM_UNLOCK_MINOR);
        Sanctum::actingAs($girl);
        Event::fake([MemberPageUpdated::class]);

        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertOk();

        $this->assertOwnHint($girl->id, ['profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'earnings', 'home']);
        $this->assertAudienceHint('boy', self::PLAN_RESOURCES);
        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
    }

    public function test_a_member_plan_change_on_the_mobile_path_also_tells_boys(): void
    {
        $girl = $this->girl(attributes: ['host_call_plan_id' => $this->plan('friendly')->id, 'host_plan_selected_at' => now()->subDays(30)]);
        $this->withdrawal($girl, self::PREMIUM_UNLOCK_MINOR);
        Sanctum::actingAs($girl);
        Event::fake([MemberPageUpdated::class]);

        $this->putJson('/api/mobile/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertOk();

        $this->assertAudienceHint('boy', self::PLAN_RESOURCES);
    }

    public function test_a_refused_member_plan_change_sends_nothing(): void
    {
        $girl = $this->girl(attributes: ['host_call_plan_id' => $this->plan('friendly')->id, 'host_plan_selected_at' => now()->subHour()]);
        $this->withdrawal($girl, self::PREMIUM_UNLOCK_MINOR);
        Sanctum::actingAs($girl);
        Event::fake([MemberPageUpdated::class]);

        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertUnprocessable();

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_an_admin_plan_change_tells_her_and_boys_but_a_wait_reset_tells_only_her(): void
    {
        $girl = $this->girl(attributes: ['host_call_plan_id' => $this->plan('friendly')->id, 'host_plan_selected_at' => now()->subHour()]);
        $this->withdrawal($girl, self::PREMIUM_UNLOCK_MINOR);
        $this->login($this->superAdmin());
        Event::fake([MemberPageUpdated::class]);

        $this->patch("/admin/users/{$girl->id}/host-plan-wait", ['reason' => 'Requested through Contact us'])->assertRedirect();
        $this->assertOwnHint($girl->id, ['profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'earnings', 'home', 'account']);
        $this->assertAudienceHintNotSent();

        Event::fake([MemberPageUpdated::class]);
        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('premium')->id, 'reason' => 'Requested through Contact us'])->assertRedirect();
        $this->assertOwnHint($girl->id, ['profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'earnings', 'home', 'account']);
        $this->assertAudienceHint('boy');
    }

    public function test_an_admin_plan_change_to_the_same_plan_sends_nothing(): void
    {
        $girl = $this->girl(attributes: ['host_call_plan_id' => $this->plan('friendly')->id, 'host_plan_selected_at' => now()->subDays(30)]);
        $this->login($this->superAdmin());
        Event::fake([MemberPageUpdated::class]);

        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('friendly')->id, 'reason' => 'Requested through Contact us'])->assertSessionHasErrors('plan_id');

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    // ---------------------------------------------------------------- G7 host terms

    public function test_accepting_host_terms_tells_boys_once_and_a_repeat_sends_nothing(): void
    {
        $girl = User::factory()->create();
        $girl->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $girl->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($girl->fresh())->postJson('/api/v1/host-terms/acceptance', ['version' => self::HOST_TERMS_VERSION, 'accepted' => true])->assertOk();

        $this->assertOwnHint($girl->id, ['account']);
        $this->assertAudienceHint('boy');

        Event::fake([MemberPageUpdated::class]);
        $this->actingAs($girl->fresh())->postJson('/api/v1/host-terms/acceptance', ['version' => self::HOST_TERMS_VERSION, 'accepted' => true])->assertOk();
        $this->assertAudienceHintNotSent();
    }

    // ---------------------------------------------------------------- helpers

    /** @param list<string> $resources */
    private function assertAudienceHint(string $role, array $resources = self::AUDIENCE_RESOURCES): void
    {
        $matching = Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === 0 && $e->audienceRole === $role && $e->resources === $resources);
        $this->assertCount(1, $matching, 'Expected exactly one audience hint for '.$role.'.');
    }

    private function assertNoAudienceHint(string $role): void
    {
        $this->assertCount(0, Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole === $role));
    }

    private function assertAudienceHintNotSent(): void
    {
        $this->assertCount(0, Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole !== null));
    }

    /** @param list<string> $resources */
    private function assertOwnHint(int $userId, array $resources): void
    {
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $userId && $e->audienceRole === null && $e->resources === $resources);
    }

    private function plan(string $slug): HostCallPlan
    {
        return HostCallPlan::query()->where('slug', $slug)->firstOrFail();
    }

    private function pendingPhotoGirl(): User
    {
        Storage::fake('local');
        $girl = $this->girl();
        $path = 'user-profile-images/'.$girl->id.'/submissions/new.jpg';
        $girl->forceFill(['pending_profile_image_path' => $path, 'profile_image_moderation_status' => 'pending'])->save();
        Storage::disk('local')->put($path, 'x');

        return $girl;
    }

    private function superAdmin(): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Realtime Administrator',
            'email' => 'admin'.uniqid().'@example.test',
            'password' => Hash::make(self::ADMIN_PASSWORD),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));

        return $admin;
    }

    private function login(AdminUser $admin): void
    {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect();
    }
}
