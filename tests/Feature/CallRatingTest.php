<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\CallRating;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** The caller rates the host once after a completed call (or skips); the host reads her ratings. */
final class CallRatingTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    private function key(): string
    {
        return 'rating-key-'.str_pad((string) ++$this->keys, 6, '0', STR_PAD_LEFT);
    }

    /** An answered call that the boy has hung up. */
    private function endedCall(User $boy, User $girl, string $type = 'video'): CallSession
    {
        $call = $this->answeredCall($boy, $girl, $type, $this->key());
        $this->travel(20)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.status', 'ended');

        return $call->fresh();
    }

    private function notices(User $girl): int
    {
        return UserNotification::query()->where('user_id', $girl->id)->where('type', 'call.rated')->count();
    }

    public function test_the_boy_rates_a_completed_call_once_and_the_payload_flips(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.rating', ['can_rate' => true]);
        $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.rating', null);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5, 'comment' => '  Lovely talk  '])
            ->assertCreated()
            ->assertJsonPath('data.rating', ['can_rate' => false, 'stars' => 5, 'skipped' => false])
            ->assertJsonPath('data.call.rating.stars', 5);

        $row = CallRating::query()->sole();
        $this->assertSame($call->id, $row->call_session_id);
        $this->assertSame($boy->id, $row->rater_user_id);
        $this->assertSame($girl->id, $row->rated_user_id);
        $this->assertSame(5, $row->stars);
        $this->assertSame('Lovely talk', $row->comment);
        $this->assertFalse($row->skipped);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertJsonPath('data.call.rating.can_rate', false);
        $this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->assertJsonPath('data.0.rating.stars', 5);
    }

    public function test_the_same_works_on_the_mobile_surface(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);

        $this->actingAs($boy)->postJson("/api/mobile/v1/calls/{$call->id}/rating", ['stars' => 4])->assertCreated();
        $this->actingAs($girl)->getJson('/api/mobile/v1/host/ratings')->assertOk()->assertJsonPath('summary.total', 1);
    }

    public function test_a_repeat_is_a_conflict_and_changes_nothing(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertCreated();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 1])->assertStatus(409)
            ->assertJsonPath('message', 'You already rated or skipped this call.');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertStatus(409);

        $this->assertSame(1, CallRating::query()->count());
        $this->assertSame(5, CallRating::query()->sole()->stars);
        $this->assertSame(1, $this->notices($girl));
    }

    public function test_skipping_is_recorded_so_the_app_never_asks_again(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertCreated()
            ->assertJsonPath('data.rating', ['can_rate' => false, 'skipped' => true]);

        $row = CallRating::query()->sole();
        $this->assertTrue($row->skipped);
        $this->assertNull($row->stars);
        $this->assertNull($row->comment);
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertJsonPath('data.call.rating', ['can_rate' => false, 'skipped' => true]);
        // A skip is final: rating afterwards is refused, and the host is never told.
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertStatus(409);
        $this->assertSame(0, $this->notices($girl));
    }

    public function test_the_host_cannot_rate_and_a_stranger_gets_not_found(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);
        $stranger = $this->boy(10);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertForbidden();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertForbidden();
        $this->actingAs($stranger)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertNotFound();
        $this->actingAs($stranger)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertNotFound();
        $this->assertSame(0, CallRating::query()->count());
    }

    public function test_calls_that_were_never_answered_or_are_still_running_cannot_be_rated(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        // Still ringing.
        $ringing = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->actingAs($boy)->postJson("/api/v1/calls/{$ringing}/rating", ['stars' => 5])->assertStatus(409);
        $this->actingAs($boy)->getJson("/api/v1/calls/{$ringing}")->assertJsonPath('data.call.rating', ['can_rate' => false]);

        // Cancelled (never answered).
        $this->actingAs($boy)->postJson("/api/v1/calls/{$ringing}/cancel")->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$ringing}/rating", ['stars' => 5])->assertStatus(409);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$ringing}/rating/skip")->assertStatus(409);

        // Rejected, missed.
        $rejected = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$rejected}/reject")->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$rejected}/rating", ['stars' => 5])->assertStatus(409);
        $missed = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->travel(46)->seconds();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$missed}")->assertJsonPath('data.call.status', 'missed');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$missed}/rating", ['stars' => 5])->assertStatus(409);

        // Answered but still ongoing.
        $ongoing = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->actingAs($boy)->postJson("/api/v1/calls/{$ongoing->id}/rating", ['stars' => 5])->assertStatus(409);

        $this->assertSame(0, CallRating::query()->count());
    }

    public function test_any_end_reason_of_an_answered_call_can_be_rated(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        // Both talk past the short call grace, then go silent: the sweeper ends it as connection_lost.
        $this->travel(30)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(600)->seconds();
        $this->artisan('calls:sweep')->assertSuccessful();
        $this->assertSame('connection_lost', $call->fresh()->end_reason);
        $this->assertSame(1, $call->fresh()->billed_minutes);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 2])->assertCreated();
    }

    public function test_a_refunded_short_call_cannot_be_rated_or_skipped_and_nobody_is_notified(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->assertSame(0, $call->fresh()->billed_minutes);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.rating', ['can_rate' => false]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 1, 'comment' => 'bad'])->assertStatus(409);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertStatus(409);
        $this->assertSame(0, CallRating::query()->count());
        $this->assertSame(0, $this->notices($girl));
    }

    public function test_a_call_refunded_after_both_sides_went_silent_cannot_be_rated(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        // No heartbeat after answer: billing stops at the answer, so the short call refund returns minute 1.
        $this->travel(600)->seconds();
        $this->artisan('calls:sweep')->assertSuccessful();
        $this->assertSame('connection_lost', $call->fresh()->end_reason);
        $this->assertSame(0, $call->fresh()->billed_minutes);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertJsonPath('data.call.rating', ['can_rate' => false]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 2])->assertStatus(409);
        $this->assertSame(0, CallRating::query()->count());
    }

    public function test_a_short_call_that_was_not_refunded_can_still_be_rated(): void
    {
        // The daily refund limit is used up (0 here), so the short call keeps minute 1 billed.
        config(['agora.call_grace_daily_limit' => 0]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->assertSame(1, $call->fresh()->billed_minutes);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertJsonPath('data.call.rating', ['can_rate' => true]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 4])->assertCreated();
    }

    public function test_the_call_history_list_shows_can_rate_false_for_a_refunded_call_and_true_for_a_long_one(): void
    {
        $boy = $this->boy(1000);
        $longCall = $this->endedCall($boy, $this->girl());
        $refundedCall = $this->answeredCall($boy, $this->girl(), 'video', $this->key());
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$refundedCall->id}/end")->assertOk();
        $this->assertSame(0, $refundedCall->fresh()->billed_minutes);

        $rows = collect($this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['can_rate' => false], $rows[$refundedCall->id]['rating']);
        $this->assertSame(['can_rate' => true], $rows[$longCall->id]['rating']);
    }

    public function test_validation_and_the_comment_guard(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);
        $url = "/api/v1/calls/{$call->id}/rating";

        $this->actingAs($boy)->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('stars');
        $this->actingAs($boy)->postJson($url, ['stars' => 0])->assertStatus(422)->assertJsonValidationErrors('stars');
        $this->actingAs($boy)->postJson($url, ['stars' => 6])->assertStatus(422)->assertJsonValidationErrors('stars');
        $this->actingAs($boy)->postJson($url, ['stars' => 'five'])->assertStatus(422)->assertJsonValidationErrors('stars');
        $this->actingAs($boy)->postJson($url, ['stars' => 3, 'comment' => str_repeat('a', 301)])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->actingAs($boy)->postJson($url, ['stars' => 3, 'comment' => 'call me on 9876543210'])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->actingAs($boy)->postJson($url, ['stars' => 3, 'comment' => 'add me on instagram'])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->actingAs($boy)->postJson($url, ['stars' => 3, 'comment' => 'mail me a@b.com'])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->assertSame(0, CallRating::query()->count(), 'A refused rating leaves the call ratable.');

        $this->actingAs($boy)->postJson($url, ['stars' => 3, 'comment' => str_repeat('a', 300)])->assertCreated();
        $this->assertSame(300, mb_strlen((string) CallRating::query()->sole()->comment));
    }

    public function test_a_blank_comment_is_stored_as_null_and_stars_are_optional_to_comment_on(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 4, 'comment' => '   '])->assertCreated();
        $this->assertNull(CallRating::query()->sole()->comment);
    }

    public function test_the_host_is_notified_once_and_her_apps_refresh(): void
    {
        $boy = $this->boy(1000);
        $boy->forceFill(['name' => 'Rohan'])->save();
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertCreated();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertStatus(409);

        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', 'call.rated')->sole();
        $this->assertSame('New call rating', $notice->title);
        $this->assertSame('Rohan rated your call 5 stars.', $notice->message);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('earnings', $event->resources, true));
    }

    public function test_the_host_sees_average_distribution_and_paginated_history_without_skips(): void
    {
        $girl = $this->girl();
        $stars = [5, 4, 4, 1, 3];
        $boys = [];
        foreach ($stars as $value) {
            $boy = $this->boy(1000, ['profile_image_path' => 'profiles/b.jpg']);
            $boys[] = $boy;
            $call = $this->endedCall($boy, $girl);
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => $value, 'comment' => "c{$value}"])->assertCreated();
        }
        $skipper = $this->boy(1000);
        $this->actingAs($skipper)->postJson('/api/v1/calls/'.$this->endedCall($skipper, $girl)->id.'/rating/skip')->assertCreated();
        $unrated = $this->boy(1000);
        $this->endedCall($unrated, $girl);

        $response = $this->actingAs($girl)->getJson('/api/v1/host/ratings')->assertOk()
            ->assertJsonPath('summary.total', 5)
            ->assertJsonPath('summary.average', 3.4)
            ->assertJsonPath('summary.distribution', ['1' => 1, '2' => 0, '3' => 1, '4' => 2, '5' => 1])
            ->assertJsonPath('meta.total', 5)
            ->assertJsonCount(5, 'data');
        $first = $response->json('data.0');
        $this->assertSame(3, $first['stars'], 'Newest first.');
        $this->assertSame('c3', $first['comment']);
        $this->assertSame('video', $first['call_type']);
        $this->assertSame(20, $first['duration_seconds']);
        $this->assertSame($boys[4]->name, $first['rater']['name']);
        $this->assertNotNull($first['rater']['photo']);
        $this->assertSame(['call_id', 'stars', 'comment', 'created_at', 'call_type', 'duration_seconds', 'rater'], array_keys($first));
        $this->assertSame(['name', 'photo'], array_keys($first['rater']), 'No ids, phone, email or handle of the boy.');

        $page = $this->actingAs($girl)->getJson('/api/v1/host/ratings?per_page=2&page=3')->assertOk()
            ->assertJsonPath('meta.last_page', 3)->assertJsonCount(1, 'data');
        $this->assertSame(5, $page->json('data.0.stars'));
        $this->actingAs($girl)->getJson('/api/v1/host/ratings?per_page=0')->assertStatus(422);
    }

    public function test_a_host_without_ratings_gets_an_empty_summary_and_a_boy_cannot_read_the_list(): void
    {
        $girl = $this->girl();
        $this->actingAs($girl)->getJson('/api/v1/host/ratings')->assertOk()
            ->assertJsonPath('summary.average', null)->assertJsonPath('summary.total', 0)
            ->assertJsonPath('summary.distribution', ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0])
            ->assertJsonPath('data', []);
        $this->actingAs($this->boy(10))->getJson('/api/v1/host/ratings')->assertForbidden();
    }

    public function test_one_hosts_ratings_never_appear_for_another(): void
    {
        $boy = $this->boy(1000);
        $one = $this->girl();
        $two = $this->girl();
        $call = $this->endedCall($boy, $one);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertCreated();

        $this->actingAs($two)->getJson('/api/v1/host/ratings')->assertOk()->assertJsonPath('summary.total', 0);
    }

    public function test_rating_is_refused_when_either_side_blocked_the_other_and_nobody_is_notified(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);
        $this->block($girl, $boy);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertJsonPath('data.call.rating', ['can_rate' => false]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 1])->assertForbidden()
            ->assertJsonPath('message', 'Rating is not available for this call.');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertForbidden();
        $this->assertSame(0, CallRating::query()->count());
        $this->assertSame(0, $this->notices($girl));

        $other = $this->boy(1000);
        $second = $this->endedCall($other, $girl);
        $this->block($other, $girl);
        $this->actingAs($other)->postJson("/api/v1/calls/{$second->id}/rating", ['stars' => 5])->assertForbidden();
        $this->assertSame(0, $this->notices($girl));
    }

    public function test_ratings_from_members_blocked_either_way_are_hidden_from_the_host_list_and_numbers(): void
    {
        $girl = $this->girl();
        $kept = $this->boy(1000);
        $blockedByHer = $this->boy(1000);
        $blockedHer = $this->boy(1000);
        foreach ([[$kept, 5], [$blockedByHer, 1], [$blockedHer, 1]] as [$boy, $stars]) {
            $call = $this->endedCall($boy, $girl);
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => $stars])->assertCreated();
        }
        $this->block($girl, $blockedByHer);
        $this->block($blockedHer, $girl);

        $response = $this->actingAs($girl)->getJson('/api/v1/host/ratings')->assertOk()
            ->assertJsonPath('summary.total', 1)->assertJsonPath('summary.average', 5)->assertJsonCount(1, 'data');
        $this->assertSame($kept->name, $response->json('data.0.rater.name'));
    }

    public function test_a_call_can_only_be_rated_within_72_hours_of_its_end(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);

        $this->travel(71)->hours();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertJsonPath('data.call.rating', ['can_rate' => true]);
        $this->travel(2)->hours();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertJsonPath('data.call.rating', ['can_rate' => false]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertStatus(409)
            ->assertJsonPath('message', 'The time to rate this call has passed.');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertStatus(409);
        $this->assertSame(0, CallRating::query()->count());
        $this->assertSame(0, $this->notices($girl));
    }

    public function test_a_stranger_gets_not_found_whatever_the_body_so_validation_is_no_oracle(): void
    {
        $boy = $this->boy(1000);
        $call = $this->endedCall($boy, $this->girl());
        $stranger = $this->boy(10);

        $this->actingAs($stranger)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 99])->assertNotFound();
        $this->actingAs($stranger)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 3, 'comment' => 'mail me a@b.com'])->assertNotFound();
        // The host is a participant but not the caller: 403 before any comment check.
        $this->actingAs($call->callee)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 3, 'comment' => 'mail me a@b.com'])->assertForbidden();
    }

    public function test_a_rating_comment_offering_a_paid_meeting_is_refused(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->endedCall($boy, $girl);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 4, 'comment' => 'paid meet tonight'])
            ->assertUnprocessable()->assertJsonValidationErrors('comment');
        $this->assertSame(0, CallRating::query()->count());

        $this->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 4, 'comment' => 'Nice to meet you, great talk'])->assertCreated();
        $this->assertSame('Nice to meet you, great talk', CallRating::query()->sole()->comment);
    }
}
