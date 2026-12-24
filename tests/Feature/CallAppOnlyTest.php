<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Calling is app-only (owner decision): a website session never gets Agora credentials, whatever headers it sends. */
final class CallAppOnlyTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->seed(NotificationTemplateSeeder::class);
    }

    /** A session (cookie) request: Sanctum gives it a transient token, not a personal access token. */
    private function asWebsite($user): static
    {
        $this->actAsAppClient = false;
        $this->app['auth']->forgetGuards(); // drop a personal-access-token user a previous step set on the sanctum guard

        // A fresh model: Sanctum::actingAs left a token on the instance used earlier.
        return $this->actingAs($user->fresh())->withHeaders(['X-Client-Platform' => 'android']);
    }

    public function test_website_session_cannot_start_accept_or_renew_a_call(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $this->asWebsite($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])
            ->assertForbidden()->assertJsonPath('message', 'Calls are available in the LUVZY app.')->assertJsonPath('code', 'calls_app_only');
        $this->asWebsite($girl)->postJson("/api/v1/calls/{$call['id']}/accept")
            ->assertForbidden()->assertJsonPath('code', 'calls_app_only');
        $this->asWebsite($boy)->postJson("/api/v1/calls/{$call['id']}/token")
            ->assertForbidden()->assertJsonPath('code', 'calls_app_only');

        $this->assertSame(1, CallSession::query()->count());
        $this->assertSame('ringing', CallSession::query()->firstOrFail()->status);
    }

    public function test_website_session_can_still_end_reject_cancel_and_read(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $this->asWebsite($boy)->getJson("/api/v1/calls/{$call['id']}")->assertOk();
        $this->asWebsite($boy)->getJson('/api/v1/calls')->assertOk();
        $this->asWebsite($girl)->postJson("/api/v1/calls/{$call['id']}/reject")->assertOk();
    }

    public function test_website_session_sees_calling_disabled_in_config_but_the_app_does_not(): void
    {
        $boy = $this->boy(100);

        $this->asWebsite($boy)->getJson('/api/v1/calls/config')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.app_id', null);

        $this->actAsAppClient = true;
        $this->actingAs($boy)->getJson('/api/v1/calls/config')->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.app_id', self::APP_ID);
    }

    public function test_app_token_works_on_the_mobile_and_the_legacy_prefix(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();

        Sanctum::actingAs($boy, ['*']);
        $this->postJson('/api/mobile/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])->assertCreated();

        // An older app build still on /api/v1 with its bearer token.
        $call = CallSession::query()->firstOrFail();
        Sanctum::actingAs($girl, ['*']);
        $this->postJson("/api/v1/calls/{$call->id}/accept")->assertOk()->assertJsonStructure(['data' => ['rtc' => ['token']]]);
        $this->postJson("/api/v1/calls/{$call->id}/token")->assertOk();
    }

    public function test_real_bearer_token_is_accepted(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $token = $boy->createToken('app')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])->assertCreated();
    }
}
