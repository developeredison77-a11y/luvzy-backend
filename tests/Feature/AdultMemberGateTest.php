<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendHostOnlineBroadcastChunk;
use App\Models\HostCallPlan;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Notifications\CampaignAudience;
use App\Services\Notifications\HostPresenceAlerts;
use Database\Seeders\HostCallPlanSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** 18+ enforcement (member.adult): no confirmed birth date or a confirmed minor keeps member features closed. */
final class AdultMemberGateTest extends TestCase
{
    use RefreshDatabase;

    /** Canonical names of every member route that is open without a confirmed adult birth date. */
    private const OPEN = [
        'api.profile.date-of-birth.store',
        'api.support.requests.index',
        'api.support.requests.store',
        'api.support.requests.show',
        'api.support.messages.store',
        'api.support.requests.read',
        'api.account.deletion',
        'api.legal.acceptance.store',
        'api.host-terms.accept',
        'api.safety.blocked.index',
        'api.safety.blocked.store',
        'api.safety.blocked.destroy',
        'api.safety.reports.store',
        'api.wallet.show',
        'api.wallet.packages',
        'api.wallet.transactions',
        'api.wallet.orders.index',
        'api.wallet.orders.show',
        'api.wallet.orders.verify',
        'api.wallet.orders.failure',
        'api.wallet.play-purchases.store',
        'api.host.earnings.overview',
        'api.host.earnings.statistics',
        'api.host.earnings.chart',
        'api.host.earnings.transactions',
        'api.host.withdrawals.eligibility',
        'api.host.withdrawals.index',
        'api.host.withdrawals.cancel',
        'api.host.payout-account.show',
        'api.host.payout-account.store',
        'api.calls.show',
        'api.calls.heartbeat',
        'api.calls.end',
        'api.calls.token',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    public function test_every_member_route_is_closed_unless_listed_as_open(): void
    {
        $girl = $this->member('girl', null);
        Sanctum::actingAs($girl);
        $this->withoutMiddleware(ThrottleRequests::class);
        $open = [];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            $middleware = $route->gatherMiddleware();
            if (! in_array('member.verified', $middleware, true) || str_ends_with($route->uri(), 'auth/me') || str_ends_with($route->uri(), 'auth/logout')) {
                continue;
            }
            $this->assertContains('member.adult', $middleware, $route->uri().' is a member route without the age gate');
            $canonical = str_starts_with($name, 'mobile.') ? substr($name, 7) : $name;
            if (in_array($canonical, self::OPEN, true)) {
                $open[] = $canonical;

                continue;
            }
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $response = $this->json($route->methods()[0], $uri, []);
            // Routes that bind a model answer 404 for a missing row before the gate runs.
            if ($response->status() !== 404) {
                $response->assertForbidden($uri)->assertJsonPath('code', 'date_of_birth_required');
                $checked++;
            }
        }

        $this->assertEqualsCanonicalizing(self::OPEN, array_values(array_unique($open)), 'every listed route exists');
        $this->assertGreaterThan(100, $checked);
    }

    public function test_a_missing_or_unconfirmed_birth_date_is_asked_for_on_both_surfaces_and_support_stays_open(): void
    {
        $missing = $this->member('boy', null);
        $unconfirmed = $this->member('boy', '2000-05-05');
        DB::table('user_profiles')->where('user_id', $unconfirmed->id)->update(['date_of_birth_confirmed_at' => null]);

        foreach ([$missing, $unconfirmed->fresh()] as $member) {
            Sanctum::actingAs($member);
            foreach (['/api/v1', '/api/mobile/v1'] as $prefix) {
                $this->getJson($prefix.'/home')->assertForbidden()->assertJsonPath('code', 'date_of_birth_required');
                $this->getJson($prefix.'/wallet')->assertOk();
                $this->postJson($prefix.'/wallet/orders', [])->assertForbidden()->assertJsonPath('code', 'date_of_birth_required');
                $this->getJson($prefix.'/calls/config')->assertForbidden()->assertJsonPath('code', 'date_of_birth_required');
                $this->getJson($prefix.'/support/requests')->assertOk();
                $this->getJson($prefix.'/auth/me')->assertOk()->assertJsonPath('user.age_check', 'required');
            }
        }
    }

    public function test_a_confirmed_minor_is_restricted_but_keeps_support(): void
    {
        $minor = $this->member('boy', now()->subYears(17)->toDateString());
        Sanctum::actingAs($minor);

        $this->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'age_restricted');
        $this->getJson('/api/v1/support/requests')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.age_check', 'restricted');
        $this->postJson('/api/v1/profile/date-of-birth', ['date_of_birth' => '1990-01-01'])
            ->assertConflict()->assertJsonPath('code', 'date_of_birth_already_set');
    }

    public function test_the_endpoint_rejects_bad_dates_without_storing_them(): void
    {
        $member = $this->member('boy', null);
        Sanctum::actingAs($member);
        $today = now('Asia/Kolkata');

        foreach ([null, 'not-a-date', '2024-13-45', $today->copy()->subYearsNoOverflow(18)->addDay()->toDateString(), $today->copy()->subYearsNoOverflow(111)->toDateString()] as $bad) {
            $this->postJson('/api/v1/profile/date-of-birth', ['date_of_birth' => $bad])
                ->assertUnprocessable()->assertJsonValidationErrors(['date_of_birth']);
        }
        $this->assertNull($member->profile()->first()->date_of_birth);
    }

    public function test_confirming_a_birth_date_opens_the_app_once(): void
    {
        $member = $this->member('boy', null);
        Sanctum::actingAs($member);

        $this->postJson('/api/mobile/v1/profile/date-of-birth', ['date_of_birth' => '1995-04-02'])
            ->assertOk()->assertJsonPath('age_check', null)->assertJsonPath('date_of_birth', '1995-04-02');
        $this->assertNotNull($member->profile()->first()->date_of_birth_confirmed_at);
        Sanctum::actingAs($member->fresh());
        $this->getJson('/api/v1/home')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.age_check', null);
        $this->postJson('/api/v1/profile/date-of-birth', ['date_of_birth' => '1990-01-01'])
            ->assertConflict()->assertJsonPath('code', 'date_of_birth_already_set');
    }

    public function test_the_same_date_as_an_unconfirmed_one_is_confirmed_and_a_waiting_girl_can_confirm(): void
    {
        $girl = $this->member('girl', '2008-01-01', verified: false);
        DB::table('user_profiles')->where('user_id', $girl->id)->update(['date_of_birth_confirmed_at' => null]);
        Sanctum::actingAs($girl->fresh());

        $this->postJson('/api/v1/profile/date-of-birth', ['date_of_birth' => '2008-01-01'])->assertOk();
        $this->assertNotNull($girl->profile()->first()->date_of_birth_confirmed_at);
    }

    public function test_members_without_a_confirmed_date_are_hidden_from_discovery_and_random_match(): void
    {
        $boy = $this->member('boy', '1995-01-01');
        $girl = $this->member('girl', '1996-01-01', name: 'Confirmed Girl');
        $unconfirmed = $this->member('girl', '1996-01-01', name: 'Unconfirmed Girl');
        DB::table('user_profiles')->where('user_id', $unconfirmed->id)->update(['date_of_birth_confirmed_at' => null]);
        $this->member('girl', null, name: 'No Date Girl');
        Sanctum::actingAs($boy);

        $this->assertSame([$girl->name], collect($this->getJson('/api/v1/home/explore')->assertOk()->json('data'))->pluck('name')->all());
        $this->getJson('/api/v1/home/profiles/'.$unconfirmed->handle())->assertNotFound();
        $names = collect($this->getJson('/api/v1/home/random-call-profiles')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertNotContains('Unconfirmed Girl', $names);
        $this->assertNotContains('No Date Girl', $names);
        $this->assertFalse($unconfirmed->fresh()->meetsAgeRule());
    }

    public function test_changing_or_clearing_a_birth_date_moves_the_confirmation(): void
    {
        $profile = $this->member('boy', '1995-01-01')->profile;
        $this->assertFalse($profile->needsBirthDate());

        $profile->update(['date_of_birth' => null]);
        $this->assertNull($profile->fresh()->date_of_birth_confirmed_at);
        $profile->update(['date_of_birth' => '1994-01-01']);
        $this->assertNotNull($profile->fresh()->date_of_birth_confirmed_at);
    }

    public function test_the_migration_confirms_real_birth_dates_and_leaves_placeholders_and_blanks(): void
    {
        $createdAt = Carbon::parse('2026-03-10 08:00:00');
        $ids = [];
        foreach (['real' => '1994-06-15', 'placeholder' => '2008-01-01', 'blank' => null] as $key => $birthDate) {
            $member = $this->member('boy', $birthDate);
            DB::table('users')->where('id', $member->id)->update(['created_at' => $createdAt]);
            $ids[$key] = $member->id;
        }
        $migration = require database_path('migrations/2026_12_28_000007_add_date_of_birth_confirmed_at_to_user_profiles.php');
        $migration->down();
        $migration->up();
        $confirmed = fn (string $key) => DB::table('user_profiles')->where('user_id', $ids[$key])->value('date_of_birth_confirmed_at');

        $this->assertSame($createdAt->toDateTimeString(), $confirmed('real'));
        $this->assertNull($confirmed('placeholder'));
        $this->assertNull($confirmed('blank'));
    }

    public function test_a_locked_member_gets_no_audience_channel_broadcast_or_promotion(): void
    {
        config(['agora.require_ring_device' => false]);
        $this->seed(NotificationTemplateSeeder::class);
        Queue::fake();
        $adult = $this->member('girl', '1996-01-01');
        $locked = $this->member('girl', '1996-01-01');
        DB::table('user_profiles')->where('user_id', $locked->id)->update(['date_of_birth_confirmed_at' => null]);
        $locked = $locked->fresh();

        $channel = Broadcast::getChannels()['App.Members.{role}'];
        $this->assertTrue($channel($adult, 'girl'));
        $this->assertFalse($channel($locked, 'girl'));

        $alerts = app(HostPresenceAlerts::class);
        $this->assertSame(HostPresenceAlerts::NOT_ONLINE, $alerts->queueOnlineBroadcast($locked->id));
        $this->assertSame(HostPresenceAlerts::SENT, $alerts->queueOnlineBroadcast($adult->id));
        $this->member('boy', '1995-01-01');
        app()->call([new SendHostOnlineBroadcastChunk($locked->id, 0, 'age'), 'handle']);
        $this->assertDatabaseCount('user_notifications', 0);
        app()->call([new SendHostOnlineBroadcastChunk($adult->id, 0, 'age'), 'handle']);
        $this->assertDatabaseCount('user_notifications', 1);

        $audience = new CampaignAudience;
        $girls = CampaignAudience::normalize(['audience_type' => 'girls']);
        $this->assertSame([$adult->id], $audience->query($girls)->pluck('users.id')->all());
        $this->assertSame([$adult->id, $locked->id], $audience->query($girls, false, NotificationTemplate::PURPOSE_TRANSACTIONAL)->orderBy('users.id')->pluck('users.id')->all());
        $campaign = (new NotificationCampaign)->forceFill(['audience_type' => 'profile_type', 'profile_type' => 'girl', 'purpose' => NotificationTemplate::PURPOSE_TRANSACTIONAL]);
        $this->assertSame(2, $audience->forCampaign($campaign)->count());
        $campaign->purpose = NotificationTemplate::PURPOSE_PROMOTIONAL;
        $this->assertSame(1, $audience->forCampaign($campaign)->count());
    }

    private function member(string $type, ?string $birthDate, bool $verified = true, string $name = 'Member'): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $plan = $type === 'girl' ? ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')] : [];
        $user->forceFill(['status' => 'active', 'is_verified' => $verified, 'presence_status' => 'online', 'chat_enabled' => true, 'profile_image_path' => 'users/x.webp', ...$plan])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => $birthDate, 'city' => 'Kochi']);
        $this->assertInstanceOf(UserProfile::class, $user->profile()->first());

        return $user->fresh();
    }
}
