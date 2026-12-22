<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Auth\CustomerRegistrationService;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AppCustomerRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_registration_accepts_and_persists_free_text_city(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $phone = '+919876543211';
        $challengeId = $this->postJson('/api/v1/app/auth/otp/request', ['phone' => $phone])
            ->assertAccepted()
            ->json('challenge_id');

        $handoff = $this->postJson('/api/v1/app/auth/otp/verify', [
            'phone' => $phone,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertAccepted()->json();

        $this->postJson('/api/v1/app/auth/register', [
            'phone' => $phone,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'App Member',
            'city' => 'Mysuru',
            'account_type' => 'girl',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ])->assertCreated()->assertJsonPath('user.city', 'Mysuru');

        $user = User::query()->where('phone_number', $phone)->firstOrFail();
        self::assertSame('Mysuru', $user->profile->city);
        self::assertSame($friendly->id, $user->host_call_plan_id);
        // Every girl earns from sign-up, on the default plan, which does not count as her own choice.
        self::assertTrue($user->is_paid_host);
        self::assertNull($user->host_plan_selected_at);
        self::assertDatabaseHas('host_call_plan_selections', [
            'host_user_id' => $user->id,
            'host_call_plan_id' => $friendly->id,
            'plan_slug' => 'friendly',
        ]);
    }

    public function test_standard_registration_assigns_friendly_only_to_girl_accounts(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $registration = app(CustomerRegistrationService::class);

        $girl = $registration->register([
            'name' => 'Girl Account',
            'email' => 'girl-registration@example.test',
            'password' => 'a-long-test-password',
            'account_type' => 'girl',
            'date_of_birth' => '1995-01-01',
            'city' => 'Pune',
        ]);
        $boy = $registration->register([
            'name' => 'Boy Account',
            'email' => 'boy-registration@example.test',
            'password' => 'a-long-test-password',
            'account_type' => 'boy',
            'date_of_birth' => '1995-01-01',
            'city' => 'Pune',
        ]);

        self::assertSame($friendly->id, $girl->fresh()->host_call_plan_id);
        self::assertTrue($girl->fresh()->is_paid_host);
        self::assertNull($boy->fresh()->host_call_plan_id);
        self::assertFalse($boy->fresh()->is_paid_host);
    }

    public function test_girl_registration_remains_available_when_friendly_plan_is_not_seeded(): void
    {
        $girl = app(CustomerRegistrationService::class)->register([
            'name' => 'Girl Without Seeded Plan',
            'email' => 'girl-without-plan@example.test',
            'password' => 'a-long-test-password',
            'account_type' => 'girl',
            'date_of_birth' => '1995-01-01',
            'city' => 'Pune',
        ]);

        // No plan exists to earn on yet: she stays a regular member (listed, free calls) until one is created.
        self::assertNull($girl->fresh()->host_call_plan_id);
        self::assertFalse($girl->fresh()->is_paid_host);
    }
}
