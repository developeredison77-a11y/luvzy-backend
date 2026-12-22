<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CallRating;
use App\Models\CallSession;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Admins can inspect the caller's rating of each call (list column and filter, call detail) and a host's ratings. */
final class AdminCallRatingsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    private function girlMember(string $name, string $phone): User
    {
        $girl = $this->member($name, $phone);
        $girl->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $girl;
    }

    private function rate(CallSession $call, ?int $stars, ?string $comment = null, bool $skipped = false): CallRating
    {
        return CallRating::query()->create([
            'call_session_id' => $call->id, 'rater_user_id' => $call->caller_id, 'rated_user_id' => $call->callee_id,
            'stars' => $stars, 'comment' => $comment, 'skipped' => $skipped,
        ]);
    }

    public function test_the_call_list_loads_rating_names_without_a_query_per_call(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->girlMember('Girl One', '+919222222222');
        $this->rate($this->callSession($boy, $girl), 4);
        $this->rate($this->callSession($boy, $girl), 5);
        $this->loginAs('operations-admin');
        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/admin/calls')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $few = $countQueries();

        foreach (range(1, 5) as $i) {
            $this->rate($this->callSession($boy, $girl), 3);
        }

        // Rater and rated names are eager loaded: more rated calls do not add queries.
        $this->assertSame($few, $countQueries());
    }

    public function test_the_call_list_shows_a_rating_per_call_and_filters_by_it(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->girlMember('Girl One', '+919222222222');
        $five = $this->callSession($boy, $girl);
        $two = $this->callSession($boy, $girl);
        $skipped = $this->callSession($boy, $girl);
        $none = $this->callSession($boy, $girl);
        $this->rate($five, 5, 'Lovely call');
        $this->rate($two, 2);
        $this->rate($skipped, null, null, true);
        $this->loginAs('operations-admin');

        $this->get('/admin/calls')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Calls/Index')
            ->has('calls.data', 4)
            ->where('summary.ratings', ['count' => 2, 'average' => 3.5, 'skipped' => 1])
            ->where('calls.data.3.id', $five->id)
            ->where('calls.data.3.rating.stars', 5)
            ->where('calls.data.3.rating.skipped', false)
            ->where('calls.data.1.rating.skipped', true)
            ->where('calls.data.1.rating.stars', null)
            ->where('calls.data.0.id', $none->id)
            ->where('calls.data.0.rating', null));

        $ids = fn (string $query): array => array_column($this->get('/admin/calls?'.$query)->assertOk()->inertiaProps('calls.data'), 'id');
        $this->assertEqualsCanonicalizing([$five->id, $two->id], $ids('rating=rated'));
        $this->assertSame([$five->id], $ids('rating=5'));
        $this->assertSame([$two->id], $ids('rating=2'));
        $this->assertSame([$skipped->id], $ids('rating=skipped'));
        $this->assertSame([$none->id], $ids('rating=unrated'));
        $this->get('/admin/calls?rating=9')->assertSessionHasErrors('rating');
    }

    public function test_the_call_detail_shows_stars_comment_and_both_people(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->girlMember('Girl One', '+919222222222');
        $call = $this->callSession($boy, $girl);
        $this->rate($call, 4, 'Friendly and on time');
        $this->loginAs('operations-admin');

        $this->get('/admin/calls/'.$call->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Calls/Show')
            ->where('call.rating.stars', 4)
            ->where('call.rating.comment', 'Friendly and on time')
            ->where('call.rating.skipped', false)
            ->where('call.rating.raterId', $boy->id)
            ->where('call.rating.raterName', 'Boy One')
            ->where('call.rating.ratedId', $girl->id)
            ->where('call.rating.ratedName', 'Girl One'));

        $unrated = $this->callSession($boy, $girl);
        $this->get('/admin/calls/'.$unrated->id)->assertInertia(fn (Assert $page) => $page->where('call.rating', null));
    }

    public function test_a_skipped_rating_has_no_stars_or_comment(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->girlMember('Girl One', '+919222222222');
        $call = $this->callSession($boy, $girl);
        $this->rate($call, null, 'ignored', true);
        $this->loginAs('operations-admin');

        $this->get('/admin/calls/'.$call->id)->assertInertia(fn (Assert $page) => $page
            ->where('call.rating.skipped', true)->where('call.rating.stars', null)->where('call.rating.comment', null));
    }

    public function test_the_host_detail_has_average_count_and_recent_ratings_but_boys_have_none(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->girlMember('Girl One', '+919222222222');
        foreach ([[5, 'Great'], [4, null], [3, 'Okay']] as [$stars, $comment]) {
            $this->rate($this->callSession($boy, $girl), $stars, $comment);
        }
        $this->rate($this->callSession($boy, $girl), null, null, true);
        $this->loginAs('super-admin');

        $this->get('/admin/users/'.$girl->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('details.calls.ratings.count', 3)
            ->where('details.calls.ratings.average', 4)
            ->where('details.calls.ratings.skippedCount', 1)
            ->where('details.calls.ratings.distribution.5', 1)
            ->where('details.calls.ratings.distribution.1', 0)
            ->has('details.calls.ratings.recent', 3)
            ->where('details.calls.ratings.recent.0.stars', 3)
            ->where('details.calls.ratings.recent.0.comment', 'Okay')
            ->where('details.calls.ratings.recent.0.rater.name', 'Boy One'));

        $boy->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        $this->get('/admin/users/'.$boy->id)->assertInertia(fn (Assert $page) => $page->where('details.calls.ratings', null));
    }

    public function test_ratings_follow_the_calls_permission(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->girlMember('Girl One', '+919222222222');
        $call = $this->callSession($boy, $girl);
        $this->rate($call, 5, 'Nice');
        $this->loginAs('customer-support');

        $this->get('/admin/calls/'.$call->id)->assertForbidden();
        $this->get('/admin/users/'.$girl->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('details.calls', null)
            ->where('ratingList', null));
        $this->get('/admin/hosts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.viewRatings', false)
            ->where('users.data.0.rating', null));
        // Sorting by rating without the permission falls back to the listing order instead of leaking it.
        $this->get('/admin/hosts?sort=rating&direction=desc')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('sorting', ['sort' => 'order_number', 'direction' => 'asc']));
    }

    public function test_the_hosts_list_shows_each_hosts_average_rating_and_sorts_by_it(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $top = $this->girlMember('Top Rated', '+919222222222');
        $low = $this->girlMember('Low Rated', '+919333333333');
        $none = $this->girlMember('Not Rated', '+919444444444');
        foreach ([5, 4] as $stars) {
            $this->rate($this->callSession($boy, $top), $stars);
        }
        $this->rate($this->callSession($boy, $low), 2);
        $this->rate($this->callSession($boy, $low), null, null, true); // A skip never counts.
        $this->loginAs('super-admin');

        $rows = fn (string $url) => collect($this->get($url)->assertOk()->viewData('page')['props']['users']['data'])->keyBy('id');
        $list = $rows('/admin/hosts');
        $this->assertSame(['average' => 4.5, 'count' => 2], $list[$top->id]['rating']);
        $this->assertSame(['average' => 2.0, 'count' => 1], $list[$low->id]['rating']);
        $this->assertSame(['average' => null, 'count' => 0], $list[$none->id]['rating']);

        $this->get('/admin/hosts?sort=rating&direction=desc')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.viewRatings', true)
            ->where('sorting', ['sort' => 'rating', 'direction' => 'desc'])
            ->where('users.data.0.id', $top->id)
            ->where('users.data.1.id', $low->id));

        // The Users list does not carry ratings (hosts only).
        $this->get('/admin/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.viewRatings', false)
            ->where('users.data.0.rating', null));
    }

    public function test_the_host_detail_lists_every_rating_with_the_rater_paginated(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $boy->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        $girl = $this->girlMember('Girl One', '+919222222222');
        foreach (range(1, 12) as $i) {
            $this->rate($this->callSession($boy, $girl), ($i % 5) + 1, $i === 12 ? 'Lovely chat' : null);
        }
        $this->rate($this->callSession($boy, $girl), null, null, true);
        $this->loginAs('super-admin');

        $this->get('/admin/users/'.$girl->id.'?account_type=girl')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('ratingList.total', 12)
            ->where('ratingList.per_page', 10)
            ->has('ratingList.data', 10)
            ->where('ratingList.data.0.stars', 3)
            ->where('ratingList.data.0.comment', 'Lovely chat')
            ->where('ratingList.data.0.rater', ['id' => $boy->id, 'name' => 'Boy One', 'accountType' => 'boy'])
            ->where('filters.account_type', 'girl'));

        // The table loads more with a button (the listings endpoint): the page always starts at the first 10, whatever the URL says.
        $this->get('/admin/users/'.$girl->id.'?ratings_page=2&ratings_per_page=50')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('ratingList.current_page', 1)
            ->where('ratingList.per_page', 10)
            ->where('ratingList.total', 12)
            ->has('ratingList.data', 10));
        $this->getJson('/admin/users/'.$girl->id.'/listings/ratings?offset=10')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('hasMore', false);

        // A rater whose account was deleted stays listed without a link.
        $newest = (int) DB::table('call_ratings')->where('rated_user_id', $girl->id)->where('skipped', false)->max('id');
        DB::table('call_ratings')->where('id', $newest)->update(['rater_user_id' => null]);
        $this->get('/admin/users/'.$girl->id)->assertInertia(fn (Assert $page) => $page->where('ratingList.data.0.rater', null));

        // Boys have no host ratings list.
        $this->get('/admin/users/'.$boy->id)->assertInertia(fn (Assert $page) => $page->where('ratingList', null));
    }
}
