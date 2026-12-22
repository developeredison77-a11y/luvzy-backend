<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\StorySetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A disabled story feed answers 404 with a machine-readable code, so clients can hide the strip instead of showing an error. */
final class StoryFeedDisabledCodeTest extends TestCase
{
    use RefreshDatabase;

    private function boy(): User
    {
        $user = User::factory()->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    public function test_the_disabled_feed_is_404_with_the_stories_disabled_code_on_both_surfaces(): void
    {
        StorySetting::current()->forceFill(['enabled' => false])->save();
        $this->actingAs($this->boy());

        foreach (['/api/v1/home/stories', '/api/mobile/v1/home/stories'] as $url) {
            $this->getJson($url)->assertNotFound()
                ->assertExactJson(['message' => __('errors.stories.unavailable'), 'code' => 'stories_disabled']);
        }
    }

    public function test_an_enabled_feed_has_no_disabled_code(): void
    {
        StorySetting::current()->forceFill(['enabled' => true])->save();

        $this->actingAs($this->boy())->getJson('/api/v1/home/stories')->assertOk();
    }
}
