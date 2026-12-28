<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeliverNotificationCampaign;
use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignRun;
use App\Models\User;
use App\Models\UserNotification;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

final class CustomerNotificationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.legacy_email_auth_enabled' => true]);
    }

    public function test_customer_registers_with_an_explicit_in_app_consent_and_can_read_only_own_inbox(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Test Member',
            'email' => 'member@example.test',
            'password' => 'secure-password-123',
            'password_confirmation' => 'secure-password-123',
            'date_of_birth' => '1995-01-01',
            'city' => 'Bengaluru',
            'account_type' => 'girl',
            'notifications_enabled' => true,
            'adult_consent' => true,
        ])->assertCreated()->assertJsonPath('user.profile_type', 'girl');

        $user = User::query()->where('email', 'member@example.test')->firstOrFail();
        $this->assertTrue($user->profile->notifications_enabled);
        // A new girl waits for admin verification before she can use the app; this test is about the inbox.
        $user->forceFill(['is_verified' => true])->save();
        UserFactory::recordHostTermsAcceptance($user);
        $other = User::factory()->create();
        $other->profile()->create(['account_type' => 'boy']);

        $this->actingAs($user)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.unread_count', 0);
        $this->actingAs($other)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data', []);

        $campaign = NotificationCampaign::query()->create([
            'title' => 'Private inbox item', 'message' => 'For one user only.', 'audience_type' => 'individual',
            'schedule_type' => 'immediate', 'status' => 'completed', 'admin_reason' => 'Test inbox ownership rules.',
        ]);
        $run = NotificationCampaignRun::query()->create([
            'campaign_id' => $campaign->id, 'scheduled_for' => now(), 'status' => 'completed',
        ]);
        $notification = UserNotification::query()->create([
            'campaign_run_id' => $run->id, 'user_id' => $user->id,
            'title' => 'Private inbox item', 'message' => 'For one user only.',
        ]);

        $this->actingAs($other)->patchJson("/api/v1/notifications/{$notification->id}/read")->assertNotFound();
        $this->actingAs($user)->getJson('/api/v1/notifications')->assertJsonPath('meta.unread_count', 1);
    }

    public function test_registration_requires_adult_consent_and_a_valid_age(): void
    {
        $payload = [
            'name' => 'Test Member', 'email' => 'minor@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
            'date_of_birth' => now()->subYears(16)->toDateString(), 'city' => 'Bengaluru',
            'account_type' => 'boy', 'adult_consent' => false,
        ];

        $this->postJson('/api/v1/auth/register', $payload)->assertUnprocessable()->assertJsonValidationErrors(['date_of_birth', 'adult_consent']);
        $this->assertDatabaseMissing('users', ['email' => 'minor@example.test']);
    }

    public function test_mobile_registration_receives_a_revocable_token_for_authenticated_api_access(): void
    {
        $server = ['HTTP_HOST' => '10.0.2.2:8002', 'SERVER_NAME' => '10.0.2.2', 'SERVER_PORT' => '8002'];
        $response = $this->withServerVariables($server)->postJson('/api/v1/auth/register', [
            'name' => 'Mobile Member',
            'email' => 'mobile@example.test',
            'password' => 'secure-password-123',
            'password_confirmation' => 'secure-password-123',
            'date_of_birth' => '1994-01-01',
            'city' => 'Mysuru',
            'account_type' => 'boy',
            'adult_consent' => true,
        ])->assertCreated();
        $token = $response->json('token');
        $this->assertIsString($token);

        $this->withServerVariables($server)->withToken($token)->getJson('/api/v1/notifications')->assertOk();
        $this->withServerVariables($server)->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => explode('|', $token, 2)[0]]);
        Auth::forgetGuards();
        $this->withServerVariables($server)->withToken($token)->getJson('/api/v1/notifications')->assertUnauthorized();
    }

    public function test_website_logout_invalidates_customer_session_without_mobile_token(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertGuest('web');
    }

    public function test_delivery_job_is_idempotent_and_respects_active_status_and_notification_opt_in(): void
    {
        $eligible = User::factory()->create(['status' => 'active']);
        $eligible->profile()->create(['account_type' => 'boy', 'notifications_enabled' => true]);
        $optedOut = User::factory()->create(['status' => 'active']);
        $optedOut->profile()->create(['account_type' => 'boy', 'notifications_enabled' => false]);
        $suspended = User::factory()->create(['status' => 'suspended']);
        $suspended->profile()->create(['account_type' => 'boy', 'notifications_enabled' => true]);

        $campaign = NotificationCampaign::query()->create([
            'title' => 'Service update', 'message' => 'A service message.', 'audience_type' => 'all',
            'schedule_type' => 'immediate', 'status' => 'queued', 'admin_reason' => 'Send a reviewed service notification to eligible test members.',
        ]);
        $run = NotificationCampaignRun::query()->create(['campaign_id' => $campaign->id, 'scheduled_for' => now(), 'status' => 'queued']);

        (new DeliverNotificationCampaign($run->id))->handle();
        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseHas('user_notifications', ['campaign_run_id' => $run->id, 'user_id' => $eligible->id]);
        $this->assertSame(1, $run->fresh()->recipient_count);
    }
}
