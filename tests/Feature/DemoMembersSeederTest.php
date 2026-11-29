<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Models\WalletAccount;
use App\Services\Legal\HostTermsService;
use Database\Seeders\DemoMembersSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DemoMembersSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_100_complete_girls_and_750_complete_boys_once(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $this->seed(DemoMembersSeeder::class);

        $girls = User::query()->whereHas('profile', fn ($profile) => $profile->where('account_type', 'girl'))->with('profile')->get();
        $boys = User::query()->whereHas('profile', fn ($profile) => $profile->where('account_type', 'boy'))->with('profile')->get();
        $this->assertCount(100, $girls);
        $this->assertCount(750, $boys);
        $this->assertSame(850, User::query()->distinct()->count('phone_number'));
        $this->assertSame(850, User::query()->distinct()->count('name'));
        $this->assertSame('+917000000001', DemoMembersSeeder::phoneFor('girl', 0));
        $this->assertSame('+918000000750', DemoMembersSeeder::phoneFor('boy', 749));

        foreach ($girls->concat($boys) as $member) {
            $this->assertMatchesRegularExpression('/^\+91[6-9]\d{9}$/', $member->phone_number);
            $this->assertSame('active', $member->status);
            $this->assertTrue($member->is_verified);
            $this->assertSame($member->getKey(), $member->order_number);
            $this->assertGreaterThanOrEqual(18, $member->profile->date_of_birth->age);
            $this->assertNotEmpty($member->profile->city);
            $this->assertNotEmpty($member->profile->interests);
            $this->assertNotNull($member->profile_image_path);
            Storage::disk('local')->assertExists($member->profile_image_path);
        }
        $this->assertTrue($girls->every(fn (User $girl): bool => $girl->host_call_plan_id !== null));
        $this->assertTrue($boys->every(fn (User $boy): bool => $boy->host_call_plan_id === null));
        $this->assertSame(850, WalletAccount::query()->count());
        $this->assertSame(70, $girls->where('presence_status', 'online')->count());
        // Every demo girl has accepted the current Host Terms, so she is not locked out or shown as offline.
        $terms = app(HostTermsService::class);
        $this->assertTrue($girls->every(fn (User $girl): bool => ! $terms->requiresAcceptance($girl)));
        $this->assertSame(100, UserAgreementAcceptance::query()->count());

        // Running it again adds and changes nothing.
        $before = User::query()->orderBy('id')->pluck('profile_image_path', 'id')->all();
        $this->seed(DemoMembersSeeder::class);
        $this->assertSame(850, User::query()->count());
        $this->assertSame($before, User::query()->orderBy('id')->pluck('profile_image_path', 'id')->all());
        $this->assertSame(100, UserAgreementAcceptance::query()->count());
    }

    public function test_demo_girls_are_listed_for_a_signed_in_boy(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $this->seed(DemoMembersSeeder::class);

        Sanctum::actingAs(User::query()->where('phone_number', DemoMembersSeeder::phoneFor('boy', 0))->firstOrFail());
        $response = $this->getJson('/api/v1/home/explore')->assertOk();

        $this->assertSame(100, $response->json('meta.total'));
        $this->assertSame('girl', $response->json('data.0.role'));
    }

    public function test_it_refuses_to_run_outside_local_or_testing(): void
    {
        $this->app['env'] = 'production';

        try {
            // Called directly: db:seed itself would first ask for confirmation in production.
            $this->app->make(DemoMembersSeeder::class)->run();
            $this->fail('The seeder ran in production.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('local or testing', $exception->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame(0, User::query()->count());
    }
}
