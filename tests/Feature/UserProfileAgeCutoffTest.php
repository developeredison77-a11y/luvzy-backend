<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The age filter uses today in India time, the date sign-up validation uses, not the UTC date. */
final class UserProfileAgeCutoffTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> the birth dates that pass the filter */
    private function allowed(string $nowUtc): array
    {
        Carbon::setTestNow(Carbon::parse($nowUtc, 'UTC'));
        foreach (['2008-12-24', '2008-12-25', '2008-12-26'] as $dob) {
            User::factory()->create()->profile()->create(['account_type' => 'boy', 'date_of_birth' => $dob, 'city' => 'Kochi']);
        }

        return UserProfile::whereAgeAllowed(UserProfile::query())->orderBy('date_of_birth')->pluck('date_of_birth')
            ->map(fn ($date) => Carbon::parse($date)->toDateString())->all();
    }

    public function test_after_india_midnight_but_before_utc_midnight_the_new_day_counts(): void
    {
        // 2026-12-24 20:00 UTC is 2026-12-25 01:30 IST: 18 years ago today is 2008-12-25.
        $this->assertSame(['2008-12-24', '2008-12-25'], $this->allowed('2026-12-24 20:00:00'));
    }

    public function test_before_india_midnight_the_previous_day_still_applies(): void
    {
        // 2026-12-24 18:00 UTC is 23:30 IST on the 24th.
        $this->assertSame(['2008-12-24'], $this->allowed('2026-12-24 18:00:00'));
    }
}
