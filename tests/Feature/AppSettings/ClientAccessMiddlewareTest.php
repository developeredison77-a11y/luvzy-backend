<?php

declare(strict_types=1);

namespace Tests\Feature\AppSettings;

use App\Models\AppSetting;
use App\Models\CallSession;
use App\Models\User;
use App\Services\AppSettings\AppSettingsService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ClientAccessMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '/api/mobile/v1';

    private const WEBSITE = '/api/v1';

    private function settings(array $values): void
    {
        AppSetting::current()->forceFill($values)->save();
        app(AppSettingsService::class)->forget();
    }

    private function member(string $type = 'boy'): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->fresh();
    }

    private function makeCall(User $caller, User $callee, string $status = 'ongoing'): CallSession
    {
        $id = DB::table('call_sessions')->insertGetId([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'audio', 'mode' => 'paid', 'status' => $status,
            'channel_name' => 'chan-'.uniqid(), 'idempotency_key' => 'ca-'.uniqid(), 'rate_coins_per_minute' => 20, 'is_billable' => true,
            'billed_minutes' => 0, 'coins_charged' => 0, 'host_earnings_paise' => 0,
            'created_at' => now()->subSeconds(5), 'updated_at' => now(),
        ]);

        return CallSession::query()->findOrFail($id);
    }

    private function assertNotGated(TestResponse $response): void
    {
        self::assertNotContains($response->getStatusCode(), [426, 503]);
    }

    /** A blocking gate by default: mandatory with only a minimum version, so the floor is 1.5.0. */
    private function versionGate(string $mode = 'mandatory', ?string $latest = null): void
    {
        $this->settings(['android_latest_version' => $latest, 'android_min_version' => '1.5.0', 'android_update_mode' => $mode, 'android_update_message' => 'Please update', 'android_update_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app']);
    }

    private function appMaintenance(): void
    {
        $this->settings(['android_maintenance_enabled' => true, 'maintenance_title' => 'Down for upgrade', 'maintenance_description' => 'Back soon', 'maintenance_restore_message' => 'About an hour']);
    }

    private function websiteMaintenance(): void
    {
        $this->settings(['website_maintenance_enabled' => true, 'maintenance_title' => 'Site down', 'maintenance_description' => 'Back soon', 'maintenance_restore_message' => 'About an hour']);
    }

    // ---------------------------------------------------------------- version gate

    public function test_mandatory_below_the_minimum_is_426_with_the_update_details(): void
    {
        $this->versionGate();

        $this->withHeader('X-App-Version', '1.4.9')->getJson(self::MOBILE.'/documents/terms')
            ->assertStatus(426)
            ->assertJsonPath('code', 'app_update_required')
            ->assertJsonPath('message', 'Please update')
            ->assertJsonPath('update.latest_version', null)
            ->assertJsonPath('update.minimum_version', '1.5.0')
            ->assertJsonPath('update.mode', 'mandatory')
            ->assertJsonPath('update.store_url', 'https://play.google.com/store/apps/details?id=in.luvzy.app');
    }

    public function test_at_or_above_the_minimum_passes_and_a_missing_or_odd_header_passes(): void
    {
        $this->versionGate();

        foreach (['1.5.0', '1.5.1', '2.0.0', '1.5.0+22', '10.0.0'] as $version) {
            $this->withHeader('X-App-Version', $version)->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
        }
        $this->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
        $this->withHeader('X-App-Version', 'garbage')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
    }

    public function test_optional_mode_never_answers_426_even_below_the_minimum(): void
    {
        $this->versionGate('optional', '2.0.0');

        foreach (['0.0.1', '1.0.0', '1.4.9', '1.9.9'] as $version) {
            $this->withHeader('X-App-Version', $version)->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
        }
        $this->assertNotGated($this->withHeader('X-App-Version', '1.0.0')->postJson(self::MOBILE.'/auth/otp/request', ['phone' => '+919876543210']));
    }

    public function test_mandatory_mode_uses_the_latest_version_as_the_floor(): void
    {
        $this->versionGate('mandatory', '2.0.0');

        $this->withHeader('X-App-Version', '1.9.9')->getJson(self::MOBILE.'/documents/terms')->assertStatus(426)->assertJsonPath('update.mode', 'mandatory');
        $this->withHeader('X-App-Version', '2.0.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
    }

    public function test_the_version_gate_does_not_apply_to_the_website_surface(): void
    {
        $this->versionGate('mandatory');

        $this->withHeader('X-App-Version', '0.0.1')->getJson(self::WEBSITE.'/documents/terms')->assertStatus(404);
    }

    public function test_version_gate_exemptions(): void
    {
        $this->versionGate();
        $member = $this->member();

        $this->withHeader('X-App-Version', '1.0.0')->getJson(self::MOBILE.'/app-status')->assertOk();
        $this->withHeader('X-App-Version', '1.0.0')->actingAs($member)->postJson(self::MOBILE.'/auth/logout')->assertSuccessful();
        $this->assertNotGated($this->withHeader('X-App-Version', '1.0.0')->postJson('/api/broadcasting/auth', []));
        $this->withHeader('X-App-Version', '1.0.0')->postJson(self::MOBILE.'/auth/otp/request', ['phone' => '+919876543210'])->assertStatus(426);
    }

    public function test_the_version_gate_never_applies_when_nothing_is_set(): void
    {
        $this->withHeader('X-App-Version', '0.0.1')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
    }

    // ---------------------------------------------------------------- app maintenance

    public function test_app_maintenance_is_503_on_the_mobile_surface_only(): void
    {
        $this->appMaintenance();

        $this->getJson(self::MOBILE.'/documents/terms')
            ->assertStatus(503)
            ->assertExactJson(['message' => 'Down for upgrade', 'code' => 'app_maintenance', 'maintenance' => ['enabled' => true, 'title' => 'Down for upgrade', 'description' => 'Back soon', 'restore_message' => 'About an hour']]);
        $this->postJson(self::MOBILE.'/auth/otp/request', ['phone' => '+919876543210'])->assertStatus(503);

        // Website surface is untouched by app maintenance.
        $this->getJson(self::WEBSITE.'/documents/terms')->assertStatus(404);
        $this->postJson(self::WEBSITE.'/website/auth/otp/request', ['phone' => 'bad'])->assertStatus(422);
    }

    public function test_maintenance_uses_a_default_message_without_a_title_and_wins_over_the_version_gate(): void
    {
        $this->versionGate();
        $this->settings(['android_maintenance_enabled' => true]);

        $this->withHeader('X-App-Version', '1.0.0')->getJson(self::MOBILE.'/documents/terms')
            ->assertStatus(503)->assertJsonPath('code', 'app_maintenance')->assertJsonPath('message', 'The app is under maintenance. Please try again later.');
    }

    public function test_app_maintenance_exemptions(): void
    {
        $this->appMaintenance();
        $member = $this->member();

        $this->getJson(self::MOBILE.'/app-status')->assertOk();
        $this->actingAs($member)->postJson(self::MOBILE.'/auth/logout')->assertSuccessful();
        $this->assertNotGated($this->postJson('/api/broadcasting/auth', []));
        // The signed lock-screen decline and server webhooks never hit the gate (a bad signature is 403, an unknown route 404, not 503).
        $this->postJson(self::MOBILE.'/push/calls/1/decline/1')->assertStatus(403);
        $this->postJson(self::WEBSITE.'/payments/razorpay/webhook', [])->assertStatus(400);
    }

    public function test_a_member_in_a_call_keeps_the_call_routes_but_cannot_start_or_accept_one(): void
    {
        $this->appMaintenance();
        $boy = $this->member();
        $girl = $this->member('girl');
        $call = $this->makeCall($boy, $girl);

        // The caller: only the call routes keep working while the call runs; every other route and a new call are gated.
        $this->actingAs($boy);
        $this->getJson(self::MOBILE.'/home')->assertStatus(503)->assertJsonPath('code', 'app_maintenance');
        $this->assertNotGated($this->getJson(self::MOBILE.'/calls/config'));
        $this->assertNotGated($this->getJson(self::MOBILE.'/calls/gift-catalog'));
        $this->getJson(self::MOBILE.'/calls/'.$call->id)->assertOk();
        $this->getJson(self::MOBILE.'/calls')->assertStatus(503);
        $this->getJson(self::MOBILE.'/wallet')->assertStatus(503);
        $this->postJson(self::MOBILE.'/calls', ['callee_id' => $girl->id, 'type' => 'audio'])->assertStatus(503)->assertJsonPath('code', 'app_maintenance');
        $this->postJson(self::MOBILE.'/calls/'.$call->id.'/end')->assertOk();
        self::assertNotSame('ongoing', CallSession::query()->findOrFail($call->id)->status);

        // Heartbeat keeps working too (its own call: the first one has ended).
        $second = $this->makeCall($boy2 = $this->member(), $girl2 = $this->member('girl'));
        $this->app['auth']->forgetGuards();
        $this->actingAs($boy2);
        $this->postJson(self::MOBILE.'/calls/'.$second->id.'/heartbeat')->assertOk();

        // The callee of a ringing call keeps reject, but accepting is refused.
        $other = $this->member();
        $ringing = $this->makeCall($other, $girl, 'ringing');
        $this->app['auth']->forgetGuards();
        $this->actingAs($girl);
        $this->postJson(self::MOBILE.'/calls/'.$ringing->id.'/accept')->assertStatus(503)->assertJsonPath('code', 'app_maintenance');
        self::assertSame('ringing', CallSession::query()->findOrFail($ringing->id)->status);
        $this->postJson(self::MOBILE.'/calls/'.$ringing->id.'/reject')->assertOk();
    }

    public function test_a_member_in_a_call_is_not_cut_off_by_the_version_gate_or_maintenance_on_gifts_and_heartbeat(): void
    {
        $boy = $this->member();
        $girl = $this->member('girl');
        $call = $this->makeCall($boy, $girl);
        DB::table('call_sessions')->where('id', $call->id)->update(['is_billable' => false, 'mode' => 'free']);
        $headers = ['X-App-Version' => '1.0.0'];

        foreach (['version', 'maintenance'] as $gate) {
            $gate === 'version' ? $this->versionGate() : $this->appMaintenance();
            $this->app['auth']->forgetGuards();
            $this->actingAs($boy);
            $this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$call->id.'/heartbeat')->assertOk();
            $this->assertNotGated($this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$call->id.'/gifts', []));
            $this->assertNotGated($this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$call->id.'/gift-requests', []));
            $this->assertNotGated($this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$call->id.'/token'));
            $this->withHeaders($headers)->postJson(self::MOBILE.'/calls', ['callee_id' => $girl->id, 'type' => 'audio'])->assertStatus($gate === 'version' ? 426 : 503);
        }

        $this->app['auth']->forgetGuards();
        $this->actingAs($girl);
        $this->assertNotGated($this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$call->id.'/gifts', []));
        $this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$call->id.'/end')->assertOk();
    }

    public function test_a_member_without_an_active_call_is_blocked_everywhere_and_an_ended_call_does_not_count(): void
    {
        $this->appMaintenance();
        $boy = $this->member();
        $girl = $this->member('girl');
        $call = $this->makeCall($boy, $girl, 'ended');

        $this->actingAs($boy);
        $this->getJson(self::MOBILE.'/home')->assertStatus(503);
        // In-call-only routes need a ringing or ongoing call; an ended one does not count.
        $this->postJson(self::MOBILE.'/calls/'.$call->id.'/token')->assertStatus(503);
        $this->getJson(self::MOBILE.'/calls/gift-catalog')->assertStatus(503);
    }

    public function test_the_call_table_is_not_read_while_no_gate_is_on(): void
    {
        $member = $this->member();
        $this->actingAs($member);
        $this->getJson(self::MOBILE.'/app-status')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(self::MOBILE.'/home')->assertOk();
        $calls = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'from "call_sessions"') && str_contains($query['query'], '"status" in'));

        self::assertSame([], array_values($calls));
    }

    public function test_a_late_end_reject_cancel_or_call_state_read_is_never_gated_even_after_the_call_left_an_active_status(): void
    {
        $boy = $this->member();
        $girl = $this->member('girl');
        $ended = $this->makeCall($boy, $girl, 'ended');
        $headers = ['X-App-Version' => '1.0.0'];

        foreach (['version', 'maintenance'] as $gate) {
            $gate === 'version' ? $this->versionGate() : $this->appMaintenance();
            $this->app['auth']->forgetGuards();
            $this->actingAs($boy);
            foreach (['end', 'reject', 'cancel', 'heartbeat'] as $action) {
                $this->assertNotGated($this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$ended->id.'/'.$action));
            }
            // Call state reads clear a ring that ended during the gate (caller polls the call, callee polls incoming).
            $this->assertNotGated($this->withHeaders($headers)->getJson(self::MOBILE.'/calls/'.$ended->id));
            $this->assertNotGated($this->withHeaders($headers)->getJson(self::MOBILE.'/calls/incoming'));
            // In-call-only route: still gated once the call is over.
            $this->withHeaders($headers)->postJson(self::MOBILE.'/calls/'.$ended->id.'/token')->assertStatus($gate === 'version' ? 426 : 503);
        }

    }

    public function test_encoded_slash_paths_cannot_dodge_the_gate(): void
    {
        $member = $this->member();

        $this->appMaintenance();
        $this->actingAs($member);
        foreach (['/api/mobile%2Fv1/home', '/api/mobile/v1%2Fhome'] as $url) {
            $this->getJson($url)->assertStatus(503)->assertJsonPath('code', 'app_maintenance');
        }
        $this->getJson('/api/mobile/v1/home')->assertStatus(503);

        $this->settings(['android_maintenance_enabled' => false]);
        $this->websiteMaintenance();
        foreach (['/api%2Fv1/home', '/api/v1%2Fhome', '/api%2fv1%2fhome'] as $url) {
            $this->getJson($url)->assertStatus(503)->assertJsonPath('code', 'website_maintenance');
        }

        $this->settings(['website_maintenance_enabled' => false]);
        $this->versionGate();
        foreach (['/api/mobile%2Fv1/home', '/api/mobile/v1%2Fhome'] as $url) {
            $this->withHeader('X-App-Version', '1.0.0')->getJson($url)->assertStatus(426)->assertJsonPath('code', 'app_update_required');
        }
    }

    public function test_an_encoded_path_to_an_exempt_route_keeps_its_exemption(): void
    {
        $this->appMaintenance();

        $this->getJson('/api/mobile%2Fv1/app-status')->assertOk();
    }

    public function test_website_signed_in_account_deletion_stays_open_but_not_on_the_app(): void
    {
        $this->websiteMaintenance();
        $this->settings(['android_maintenance_enabled' => true]);
        $member = $this->member();

        // Reaches the controller (validation), not the gate.
        $this->actingAs($member)->postJson(self::WEBSITE.'/account/deletion', [])->assertStatus(422);
        $this->postJson(self::MOBILE.'/account/deletion', [])->assertStatus(503)->assertJsonPath('code', 'app_maintenance');
    }

    // ---------------------------------------------------------------- website maintenance

    public function test_website_maintenance_blocks_the_website_including_sign_in_but_not_the_app(): void
    {
        $this->websiteMaintenance();

        $this->postJson(self::WEBSITE.'/website/auth/otp/request', ['phone' => '+919876543210'])
            ->assertStatus(503)->assertJsonPath('code', 'website_maintenance')->assertJsonPath('maintenance.title', 'Site down');
        $this->postJson(self::WEBSITE.'/website/auth/register', [])->assertStatus(503);
        $this->actingAs($this->member())->getJson(self::WEBSITE.'/home')->assertStatus(503);

        // The app surface is untouched by website maintenance.
        $this->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
        $this->postJson(self::MOBILE.'/auth/otp/request', ['phone' => 'bad'])->assertStatus(422);
    }

    public function test_website_maintenance_exemptions(): void
    {
        $this->websiteMaintenance();
        $member = $this->member();

        $this->getJson(self::WEBSITE.'/app-status')->assertOk();
        $this->getJson(self::WEBSITE.'/documents/terms')->assertStatus(404);
        $this->assertNotGated($this->postJson('/api/broadcasting/auth', []));
        // Signed-out account deletion and its SMS code reach their controllers (validation, not 503).
        $this->postJson(self::WEBSITE.'/website/account/deletion/otp', [])->assertStatus(422);
        $this->postJson(self::WEBSITE.'/website/account/deletion/confirm', [])->assertStatus(422);
        // Webhooks.
        $this->postJson(self::WEBSITE.'/payments/razorpay/webhook', [])->assertStatus(400);
        $this->postJson(self::WEBSITE.'/agora/notifications', [])->assertStatus(404);
        $this->postJson(self::WEBSITE.'/app/auth/logout')->assertStatus(401);
        $this->actingAs($member)->postJson(self::WEBSITE.'/auth/logout')->assertSuccessful();
    }

    public function test_website_call_rules_match_the_app(): void
    {
        $this->websiteMaintenance();
        $boy = $this->member();
        $girl = $this->member('girl');
        $call = $this->makeCall($boy, $girl);

        $this->actingAs($boy);
        $this->postJson(self::WEBSITE.'/calls/'.$call->id.'/heartbeat')->assertOk();
        $this->postJson(self::WEBSITE.'/calls', ['callee_id' => $girl->id, 'type' => 'audio'])->assertStatus(503);
    }

    public function test_the_admin_panel_is_never_affected(): void
    {
        $this->appMaintenance();
        $this->settings(['website_maintenance_enabled' => true]);

        $this->get('/admin/login')->assertOk();
    }

    // ---------------------------------------------------------------- surface follows the credential on /api/v1

    private function appToken(User $member): string
    {
        return $member->createToken('app')->plainTextToken;
    }

    public function test_website_maintenance_does_not_gate_an_app_token_on_shared_home_urls(): void
    {
        $this->websiteMaintenance();
        $member = $this->member();
        // The app loads feed data and images (profile photos, story media) from `/api/v1/home/...` with its bearer token.
        $url = self::WEBSITE.'/home/stories';

        // A browser session and a guest are the website.
        $this->actingAs($member)->getJson($url)->assertStatus(503)->assertJsonPath('code', 'website_maintenance');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withToken($this->appToken($member))->getJson($url)->assertSuccessful();
    }

    public function test_android_maintenance_and_version_gate_apply_to_an_app_token_on_the_shared_paths(): void
    {
        $member = $this->member();
        $token = $this->appToken($member);

        $this->appMaintenance();
        $this->withToken($token)->getJson(self::WEBSITE.'/wallet')->assertStatus(503)->assertJsonPath('code', 'app_maintenance');
        // A website session is the website: Android maintenance does not touch it.
        $this->flushHeaders();
        $this->actingAs($member)->getJson(self::WEBSITE.'/wallet')->assertOk();

        $this->settings(['android_maintenance_enabled' => false]);
        $this->versionGate('mandatory');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->withHeader('X-App-Version', '1.0.0')->getJson(self::WEBSITE.'/wallet')->assertStatus(426)->assertJsonPath('code', 'app_update_required');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->withHeader('X-App-Version', '2.0.0')->getJson(self::WEBSITE.'/wallet')->assertOk();
        $this->flushHeaders();
        $this->actingAs($member)->withHeader('X-App-Version', '1.0.0')->getJson(self::WEBSITE.'/wallet')->assertOk();
    }

    public function test_a_client_header_cannot_move_a_guest_to_the_app_surface(): void
    {
        $this->versionGate('mandatory');
        $this->appMaintenance();

        // No credential on a shared path: website surface, which has no gate here.
        $this->withHeader('X-App-Version', '1.0.0')->getJson(self::WEBSITE.'/documents/terms')->assertStatus(404);
    }

    // ---------------------------------------------------------------- payment confirmation

    public function test_the_payment_confirmation_route_stays_open_for_a_signed_in_member_under_every_gate(): void
    {
        $member = $this->member();
        $token = $this->appToken($member);
        $gates = [
            'app maintenance' => fn () => $this->appMaintenance(),
            'website maintenance' => fn () => $this->websiteMaintenance(),
            'version gate' => fn () => $this->versionGate('mandatory'),
        ];

        foreach ($gates as $name => $turnOn) {
            $this->settings(['android_maintenance_enabled' => false, 'website_maintenance_enabled' => false, 'android_latest_version' => null, 'android_min_version' => null, 'android_update_mode' => 'optional']);
            $turnOn();
            $this->app['auth']->forgetGuards();

            // Reaches the controller (validation: 422), never 503/426.
            $this->withToken($token)->withHeader('X-App-Version', '1.0.0')->postJson(self::MOBILE.'/wallet/orders/999999/verify', [])->assertStatus(422);
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->withHeader('X-App-Version', '1.0.0')->postJson(self::WEBSITE.'/wallet/orders/999999/verify', [])->assertStatus(422);
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
            $session = $this->actingAs($member)->postJson(self::WEBSITE.'/wallet/orders/999999/verify', []);
            self::assertNotContains($session->getStatusCode(), [426, 503], $name);
        }

        // Creating an order stays gated for a signed-in member.
        $this->settings(['android_maintenance_enabled' => true]);
        $this->withToken($token)->postJson(self::MOBILE.'/wallet/orders', [])->assertStatus(503);
    }

    public function test_the_play_purchase_verification_route_stays_open_but_play_order_creation_stays_gated(): void
    {
        $member = $this->member();
        $token = $this->appToken($member);
        $gates = [
            'app maintenance' => fn () => $this->appMaintenance(),
            'website maintenance' => fn () => $this->websiteMaintenance(),
            'version gate' => fn () => $this->versionGate('mandatory'),
        ];

        foreach ($gates as $name => $turnOn) {
            $this->settings(['android_maintenance_enabled' => false, 'website_maintenance_enabled' => false, 'android_latest_version' => null, 'android_min_version' => null, 'android_update_mode' => 'optional']);
            $turnOn();
            $this->app['auth']->forgetGuards();

            // Verification reaches the controller (never the 503/426 gate response).
            foreach ([self::MOBILE, self::WEBSITE] as $prefix) {
                $response = $this->withToken($token)->withHeader('X-App-Version', '1.0.0')->postJson($prefix.'/wallet/play/purchases', []);
                self::assertNotContains($response->getStatusCode(), [426, 503], $name.' '.$prefix);
                $this->app['auth']->forgetGuards();
            }
            $this->flushHeaders();
            $session = $this->actingAs($member)->postJson(self::WEBSITE.'/wallet/play/purchases', []);
            self::assertNotContains($session->getStatusCode(), [426, 503], $name);
        }

        // Creating a Play order stays gated for a signed-in member.
        $this->settings(['android_maintenance_enabled' => true]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson(self::MOBILE.'/wallet/play/orders', [])->assertStatus(503);
    }

    // ---------------------------------------------------------------- fail open

    public function test_a_settings_failure_never_blocks_members_or_webhooks(): void
    {
        $member = $this->member();
        $token = $this->appToken($member);
        Schema::drop('app_settings');
        app(AppSettingsService::class)->forget();

        $this->withToken($token)->getJson(self::MOBILE.'/wallet')->assertOk();
        $this->postJson(self::WEBSITE.'/payments/razorpay/webhook', [])->assertStatus(400);
        $this->getJson(self::WEBSITE.'/documents/terms')->assertStatus(404);
    }
}
