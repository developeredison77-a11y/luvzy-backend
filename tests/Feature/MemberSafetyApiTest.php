<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MemberSafetyApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_safety_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/v1/safety/blocked')->assertUnauthorized();
        $this->deleteJson('/api/v1/safety/blocked/1')->assertUnauthorized();
        $this->postJson('/api/v1/safety/reports', ['user_id' => 1, 'category' => 'spam'])->assertUnauthorized();
    }

    public function test_blocked_list_is_paginated_scoped_to_the_member_and_exposes_only_public_fields(): void
    {
        $viewer = $this->member('boy');
        $withPhoto = $this->member('girl', ['profile_image_path' => 'profiles/a.jpg']);
        $withoutPhoto = $this->member('girl');
        $stranger = $this->member('girl');
        $other = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $withPhoto->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $withoutPhoto->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $stranger->id, 'type' => 'follow']);
        UserInteraction::query()->create(['user_id' => $other->id, 'target_user_id' => $stranger->id, 'type' => 'block']);

        $response = $this->actingAs($viewer)->getJson('/api/v1/safety/blocked?per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);
        $first = $response->json('data.0');
        $this->assertSame(['age', 'blocked_at', 'id', 'name', 'photo', 'scope'], collect($first)->keys()->sort()->values()->all());

        $page2 = $this->getJson('/api/v1/safety/blocked?per_page=1&page=2')->assertOk()->json('data.0');
        $byId = collect([$first, $page2])->keyBy('id');
        $this->assertEqualsCanonicalizing([$withPhoto->id, $withoutPhoto->id], $byId->keys()->all());
        $this->assertSame(route('api.website.home.profile-photo', ['user' => $withPhoto->id]), $byId[$withPhoto->id]['photo']);
        $this->assertNull($byId[$withoutPhoto->id]['photo']);
        $this->assertSame(25, $byId[$withPhoto->id]['age']);
        $this->assertNotNull($byId[$withPhoto->id]['blocked_at']);

        $this->getJson('/api/v1/safety/blocked?per_page=500')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->actingAs($other)->getJson('/api/v1/safety/blocked')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $stranger->id);
    }

    public function test_unblock_is_idempotent_and_only_touches_the_callers_own_block(): void
    {
        $viewer = $this->member('boy');
        $target = $this->member('girl');
        $other = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $target->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $target->id, 'type' => 'follow']);
        UserInteraction::query()->create(['user_id' => $other->id, 'target_user_id' => $target->id, 'type' => 'block']);

        $this->actingAs($viewer)->deleteJson("/api/v1/safety/blocked/{$target->id}")->assertOk()->assertJsonPath('active', false);
        $this->deleteJson("/api/v1/safety/blocked/{$target->id}")->assertOk()->assertJsonPath('active', false);
        $this->deleteJson('/api/v1/safety/blocked/999999')->assertOk()->assertJsonPath('active', false);

        $this->assertDatabaseMissing('user_interactions', ['user_id' => $viewer->id, 'target_user_id' => $target->id, 'type' => 'block']);
        $this->assertDatabaseHas('user_interactions', ['user_id' => $viewer->id, 'target_user_id' => $target->id, 'type' => 'follow']);
        $this->assertDatabaseHas('user_interactions', ['user_id' => $other->id, 'target_user_id' => $target->id, 'type' => 'block']);
    }

    public function test_a_member_can_unblock_through_the_interaction_endpoint_even_when_the_target_is_no_longer_eligible(): void
    {
        $viewer = $this->member('boy');
        $target = $this->member('girl');
        $sameType = $this->member('boy');

        $this->actingAs($viewer)->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'block', 'active' => true])->assertOk()->assertJson(['active' => true]);
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $sameType->id, 'type' => 'block']);
        $target->forceFill(['status' => 'suspended'])->save();

        // Creating a new interaction with an ineligible target is still refused ...
        $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'like', 'active' => true])->assertNotFound();
        // ... but turning one off always works.
        $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'block', 'active' => false])->assertOk()->assertJson(['active' => false]);
        $this->putJson("/api/v1/home/interactions/{$sameType->id}", ['type' => 'block', 'active' => false])->assertOk()->assertJson(['active' => false]);
        $this->assertSame(0, UserInteraction::query()->where('user_id', $viewer->id)->where('type', 'block')->count());
        $this->putJson("/api/v1/home/interactions/{$viewer->id}", ['type' => 'block', 'active' => false])->assertNotFound();
    }

    public function test_report_creates_an_open_row_with_stripped_details_and_does_not_block_by_default(): void
    {
        $reporter = $this->member('boy');
        $target = $this->member('girl');

        $response = $this->actingAs($reporter)->postJson('/api/v1/safety/reports', [
            'user_id' => $target->id,
            'category' => 'harassment',
            'details' => '  <b>Keeps</b> messaging me<script>alert(1)</script>  ',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('blocked', false);
        $this->assertSame(['created_at', 'id', 'status'], collect($response->json('data'))->keys()->sort()->values()->all());

        $report = UserReport::query()->findOrFail($response->json('data.id'));
        $this->assertSame($reporter->id, $report->reporter_user_id);
        $this->assertSame($target->id, $report->reported_user_id);
        $this->assertSame('harassment', $report->category);
        $this->assertSame('Keeps messaging mealert(1)', $report->description);
        $this->assertSame('normal', $report->priority);
        $this->assertSame(0, UserInteraction::query()->where('type', 'block')->count());
    }

    public function test_report_validation_rejects_self_unknown_users_bad_categories_and_long_details(): void
    {
        $reporter = $this->member('boy');
        $target = $this->member('girl');
        $this->actingAs($reporter);

        $this->postJson('/api/v1/safety/reports', ['user_id' => $reporter->id, 'category' => 'spam'])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson('/api/v1/safety/reports', ['user_id' => 999999, 'category' => 'spam'])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'because'])->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id])->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'spam', 'details' => str_repeat('a', 1001)])->assertUnprocessable()->assertJsonValidationErrors('details');
        $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'spam', 'block' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('block');
        $this->assertSame(0, UserReport::query()->count());
    }

    public function test_an_inactive_reporter_is_refused(): void
    {
        $reporter = $this->member('boy', ['status' => 'suspended']);
        $target = $this->member('girl');

        $this->actingAs($reporter)->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'spam'])->assertUnauthorized();
        $this->assertSame(0, UserReport::query()->count());
    }

    public function test_an_open_report_for_the_same_reporter_target_and_category_is_returned_instead_of_duplicated(): void
    {
        $reporter = $this->member('boy');
        $target = $this->member('girl');
        $otherReporter = $this->member('boy');
        $payload = ['user_id' => $target->id, 'category' => 'spam', 'details' => 'First'];

        $id = $this->actingAs($reporter)->postJson('/api/v1/safety/reports', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/safety/reports', [...$payload, 'details' => 'Second'])->assertOk()
            ->assertJsonPath('data.id', $id)->assertJsonPath('duplicate', true);
        $this->postJson('/api/v1/safety/reports', [...$payload, 'category' => 'impersonation'])->assertCreated();
        $this->actingAs($otherReporter)->postJson('/api/v1/safety/reports', $payload)->assertCreated();
        $this->assertSame(3, UserReport::query()->count());
        $this->assertSame('First', UserReport::query()->findOrFail($id)->description);

        // Once the admin resolves it, the member may report again.
        UserReport::query()->whereKey($id)->update(['status' => 'resolved']);
        $this->actingAs($reporter)->postJson('/api/v1/safety/reports', $payload)->assertCreated();
        $this->assertSame(4, UserReport::query()->count());
    }

    public function test_report_with_block_also_blocks_even_for_a_duplicate_report(): void
    {
        $reporter = $this->member('boy');
        $target = $this->member('girl');
        $payload = ['user_id' => $target->id, 'category' => 'spam'];

        $this->actingAs($reporter)->postJson('/api/v1/safety/reports', $payload)->assertCreated();
        $this->assertSame(0, UserInteraction::query()->where('type', 'block')->count());

        $this->postJson('/api/v1/safety/reports', [...$payload, 'block' => true])->assertOk()->assertJsonPath('blocked', true);
        $this->postJson('/api/v1/safety/reports', [...$payload, 'block' => true])->assertOk();
        $this->assertSame(1, UserInteraction::query()->where(['user_id' => $reporter->id, 'target_user_id' => $target->id, 'type' => 'block'])->count());
        $this->getJson('/api/v1/safety/blocked')->assertOk()->assertJsonPath('data.0.id', $target->id);
    }

    public function test_reports_are_throttled_to_ten_per_hour_per_member(): void
    {
        $reporter = $this->member('boy');
        $target = $this->member('girl');
        $this->actingAs($reporter);

        foreach (range(1, 10) as $attempt) {
            $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'spam'])->assertSuccessful();
        }
        $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'spam'])->assertTooManyRequests();
        $this->actingAs($this->member('boy'))->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'spam'])->assertCreated();
    }

    private function member(string $type, array $attributes = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$attributes])->save();
        $user->profile()->create([
            'account_type' => $type,
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => 'Test City',
        ]);

        return $user;
    }
}
