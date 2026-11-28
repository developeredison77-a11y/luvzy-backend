<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LikesReceivedApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_members_who_liked_or_showed_interest_newest_first_with_their_flags(): void
    {
        $viewer = $this->member('boy');
        $liker = $this->member('girl', [], ['name' => 'Liker Girl']);
        $interested = $this->member('girl', [], ['name' => 'Interested Girl']);
        $both = $this->member('girl', [], ['name' => 'Both Girl']);
        $outgoingOnly = $this->member('girl', [], ['name' => 'Outgoing Only']);
        $likedSomeoneElse = $this->member('girl', [], ['name' => 'Liked Someone Else']);

        $this->like($liker, $viewer, now()->subHours(3));
        $this->interest($interested, $viewer, now()->subHour());
        $this->like($both, $viewer, now()->subDays(2));
        $this->interest($both, $viewer, now()->subMinutes(5));
        $this->like($viewer, $outgoingOnly, now()->subMinutes(1));
        $this->like($likedSomeoneElse, $this->member('boy'), now());
        // The viewer liked one of them back.
        $this->like($viewer, $liker, now()->subMinutes(2));

        $response = $this->asMember($viewer)->getJson('/api/v1/home/likes-received')->assertOk();

        $this->assertSame(['Both Girl', 'Interested Girl', 'Liker Girl'], array_column($response->json('data'), 'name'));
        $response->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $both->id)
            ->assertJsonPath('data.0.liked_you', true)
            ->assertJsonPath('data.0.interested_in_you', true)
            ->assertJsonPath('data.0.liked_back', false)
            ->assertJsonPath('data.1.liked_you', false)
            ->assertJsonPath('data.1.interested_in_you', true)
            ->assertJsonPath('data.2.liked_you', true)
            ->assertJsonPath('data.2.interested_in_you', false)
            ->assertJsonPath('data.2.liked_back', true)
            ->assertJsonPath('data.0.role', 'girl')
            ->assertJsonPath('data.0.verified', true);
        $this->assertNotNull($response->json('data.0.received_at'));
        $this->assertTrue(strtotime($response->json('data.0.received_at')) > strtotime($response->json('data.1.received_at')));

        // Every listed member can be opened by this viewer.
        foreach ($response->json('data') as $person) {
            $this->asMember($viewer)->getJson("/api/v1/home/profiles/{$person['id']}")->assertOk();
        }
    }

    public function test_hides_members_the_viewer_may_not_see(): void
    {
        $viewer = $this->member('boy');
        $visible = $this->member('girl', [], ['name' => 'Visible Girl']);
        // Members confirm 18+ when they register, so no saved birth date is fine; a saved date under 18 is not.
        $noBirthDate = $this->member('girl', ['date_of_birth' => null], ['name' => 'No Birth Date Girl']);
        $hidden = [
            $this->member('boy', [], ['name' => 'Same Type Boy']),
            $this->member('girl', [], ['name' => 'Unverified Girl', 'is_verified' => false]),
            $this->member('girl', [], ['name' => 'Suspended Girl', 'status' => 'suspended']),
            $this->member('girl', ['date_of_birth' => now()->subYears(17)->toDateString()], ['name' => 'Minor Girl']),
            $this->member('girl', [], ['name' => 'Paid Host Without Plan', 'is_paid_host' => true]),
        ];
        $blockedByViewer = $this->member('girl', [], ['name' => 'Blocked By Viewer']);
        $blockedViewer = $this->member('girl', [], ['name' => 'Blocked The Viewer']);
        foreach ([$visible, $noBirthDate, ...$hidden, $blockedByViewer, $blockedViewer] as $person) {
            $this->like($person, $viewer, now()->subMinute());
        }
        $this->block($viewer, $blockedByViewer);
        $this->block($blockedViewer, $viewer);

        $names = $this->asMember($viewer)->getJson('/api/v1/home/likes-received')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->json('data.*.name');
        sort($names);
        $this->assertSame(['No Birth Date Girl', 'Visible Girl'], $names);
    }

    public function test_girls_see_boys_who_liked_them_including_boys_without_a_birth_date(): void
    {
        $viewer = $this->member('girl');
        $boy = $this->member('boy', ['date_of_birth' => null, 'city' => null], ['name' => 'Blank Birth Date Boy']);
        $minorBoy = $this->member('boy', ['date_of_birth' => now()->subYears(16)->toDateString()], ['name' => 'Minor Boy']);
        $this->like($boy, $viewer, now());
        $this->like($minorBoy, $viewer, now());

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Blank Birth Date Boy');
    }

    public function test_paginates_and_searches_by_name_or_city(): void
    {
        $viewer = $this->member('boy');
        foreach (range(1, 3) as $index) {
            $this->like($this->member('girl', ['city' => $index === 2 ? 'Mysuru' : 'Pune'], ['name' => "Girl {$index}"]), $viewer, now()->subMinutes($index));
        }

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(2, 'data');
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Girl 3');
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?q=mysu')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Girl 2');
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?q=Girl%201')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        // LIKE wildcards in the search are literal characters.
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?q=%25')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_requires_an_adult_signed_in_member(): void
    {
        $this->getJson('/api/v1/home/likes-received')->assertUnauthorized();

        $minor = $this->member('boy', ['date_of_birth' => now()->subYears(17)->toDateString()]);
        $this->like($this->member('girl'), $minor, now());
        $this->asMember($minor)->getJson('/api/v1/home/likes-received')->assertForbidden();
    }

    public function test_one_member_never_sees_likes_received_by_another(): void
    {
        $viewer = $this->member('boy');
        $other = $this->member('boy');
        $this->like($this->member('girl', [], ['name' => 'For The Other Boy']), $other, now());

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('data', []);
    }

    public function test_liked_back_is_true_when_the_viewer_sent_an_interest_and_false_for_unrelated_or_incoming_only(): void
    {
        $viewer = $this->member('boy');
        $interestSent = $this->member('girl', [], ['name' => 'Interest Sent']);
        $nothingSent = $this->member('girl', [], ['name' => 'Nothing Sent']);
        $this->like($interestSent, $viewer, now()->subHours(2));
        $this->like($nothingSent, $viewer, now()->subHours(3));
        // The viewer showed interest in one, and liked an unrelated member who never liked the viewer.
        $this->interest($viewer, $interestSent, now()->subHour());
        $this->like($viewer, $this->member('girl'), now());

        $byName = collect($this->asMember($viewer)->getJson('/api/v1/home/likes-received')->assertOk()->json('data'))->keyBy('name');

        $this->assertTrue($byName['Interest Sent']['liked_back']);
        $this->assertFalse($byName['Nothing Sent']['liked_back']);
    }

    public function test_received_at_uses_the_later_of_a_like_and_an_interest_in_either_order(): void
    {
        $viewer = $this->member('boy');
        $likeLater = $this->member('girl', [], ['name' => 'Like Later']);
        $interestLater = $this->member('girl', [], ['name' => 'Interest Later']);
        $middle = $this->member('girl', [], ['name' => 'Middle']);
        $likeLaterAt = now()->subMinutes(10)->startOfSecond();
        $interestLaterAt = now()->subMinutes(20)->startOfSecond();

        $this->interest($likeLater, $viewer, now()->subDays(3));
        $this->like($likeLater, $viewer, $likeLaterAt);
        $this->like($interestLater, $viewer, now()->subDays(4));
        $this->interest($interestLater, $viewer, $interestLaterAt);
        $this->like($middle, $viewer, now()->subMinutes(15));

        $response = $this->asMember($viewer)->getJson('/api/v1/home/likes-received')->assertOk();

        // Listed by the later event of each member, and each member only once.
        $this->assertSame(['Like Later', 'Middle', 'Interest Later'], array_column($response->json('data'), 'name'));
        $response->assertJsonPath('meta.total', 3);
        $this->assertSame($likeLaterAt->getTimestamp(), strtotime((string) $response->json('data.0.received_at')));
        $this->assertSame($interestLaterAt->getTimestamp(), strtotime((string) $response->json('data.2.received_at')));
        $this->assertTrue($response->json('data.0.liked_you') && $response->json('data.0.interested_in_you'));
    }

    public function test_equal_timestamps_order_by_newest_member_id_so_pages_never_repeat_or_skip_a_member(): void
    {
        $viewer = $this->member('boy');
        $at = now()->subHour()->startOfSecond();
        $ids = [];
        foreach (range(1, 5) as $index) {
            $girl = $this->member('girl', [], ['name' => "Tied {$index}"]);
            $ids[] = $girl->id;
            $this->like($girl, $viewer, $at);
        }

        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $response = $this->asMember($viewer)->getJson("/api/v1/home/likes-received?per_page=2&page={$page}")->assertOk()
                ->assertJsonPath('meta.total', 5)->assertJsonPath('meta.last_page', 3);
            array_push($seen, ...array_column($response->json('data'), 'id'));
        }

        $this->assertSame(array_reverse($ids), $seen);
        $this->assertCount(5, array_unique($seen));
    }

    public function test_a_member_with_several_rows_is_counted_once_and_a_withdrawn_like_disappears(): void
    {
        $viewer = $this->member('boy');
        $girl = $this->member('girl', [], ['name' => 'Twice']);
        $withdrawn = $this->member('girl', [], ['name' => 'Withdrawn']);
        $this->like($girl, $viewer, now()->subDay());
        $this->interest($girl, $viewer, now()->subHour());
        $this->like($withdrawn, $viewer, now());
        DB::table('user_interactions')->where('user_id', $withdrawn->id)->where('target_user_id', $viewer->id)->delete();

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Twice');
    }

    public function test_other_interaction_types_do_not_count_as_a_like(): void
    {
        $viewer = $this->member('boy');
        $follower = $this->member('girl', [], ['name' => 'Only Follows']);
        DB::table('user_interactions')->insert(['user_id' => $follower->id, 'target_user_id' => $viewer->id, 'type' => 'follow', 'created_at' => now(), 'updated_at' => now()]);

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_search_also_matches_the_occupation_and_an_empty_query_lists_everyone(): void
    {
        $viewer = $this->member('boy');
        $designer = $this->member('girl', ['occupation' => 'Astronaut'], ['name' => 'Plain Name']);
        $this->like($designer, $viewer, now());
        $this->like($this->member('girl', ['occupation' => 'Teacher'], ['name' => 'Other Name']), $viewer, now()->subMinute());

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?q=astro')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Plain Name');
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?q=%20%20')
            ->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_paid_hosts_with_a_call_plan_are_listed(): void
    {
        $viewer = $this->member('boy');
        $plan = HostCallPlan::query()->create([
            'name' => 'Basic', 'slug' => 'basic-likes-test', 'chat_message_limit' => 20, 'chat_coins_per_package' => 40,
            'audio_coins_per_minute' => 10, 'video_coins_per_minute' => 20, 'commission_percentage' => 30, 'is_active' => true,
        ]);
        $host = $this->member('girl', [], ['name' => 'Planned Host', 'is_paid_host' => true, 'host_call_plan_id' => $plan->id]);
        $this->like($host, $viewer, now());

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Planned Host');
    }

    public function test_validates_the_query_parameters(): void
    {
        $viewer = $this->member('boy');

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?per_page=0')->assertUnprocessable();
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?per_page=101')->assertUnprocessable();
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?page=0')->assertUnprocessable();
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?q='.str_repeat('a', 101))->assertUnprocessable();
        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?per_page=100&page=1')->assertOk();
    }

    public function test_a_page_beyond_the_last_is_empty_but_keeps_the_totals(): void
    {
        $viewer = $this->member('boy');
        $this->like($this->member('girl'), $viewer, now());

        $this->asMember($viewer)->getJson('/api/v1/home/likes-received?page=5')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.current_page', 5);
    }

    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    /** @param array<string, mixed> $profile @param array<string, mixed> $user */
    private function member(string $type, array $profile = [], array $user = []): User
    {
        $member = User::factory()->acceptedHostTermsIf($type === 'girl')->create(array_merge(['status' => 'active', 'is_verified' => true], $user));
        $member->profile()->create(array_merge([
            'account_type' => $type,
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => 'Test City',
        ], $profile));

        return $member;
    }

    private function like(User $from, User $to, \DateTimeInterface $at): void
    {
        DB::table('user_interactions')->insert(['user_id' => $from->id, 'target_user_id' => $to->id, 'type' => 'like', 'created_at' => $at, 'updated_at' => $at]);
    }

    private function interest(User $from, User $to, \DateTimeInterface $at): void
    {
        DB::table('interests')->insert(['user_id' => $from->id, 'target_user_id' => $to->id, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function block(User $from, User $to): void
    {
        DB::table('user_interactions')->insert(['user_id' => $from->id, 'target_user_id' => $to->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);
    }
}
