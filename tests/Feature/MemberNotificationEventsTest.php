<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Events\StoryApproved;
use App\Events\StoryRejected;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserNotification;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Payments\CoinPurchaseService;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PayoutAccountFixture;
use Tests\TestCase;

final class MemberNotificationEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(NotificationTemplateSeeder::class);
    }

    public function test_story_approval_by_a_reviewer_notifies_the_owner_once(): void
    {
        $owner = $this->member('girl');
        $reviewed = $this->story($owner, ['approved_by' => $this->admin()->id]);

        event(new StoryApproved($reviewed));
        event(new StoryApproved($reviewed));

        $rows = UserNotification::query()->where('user_id', $owner->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('story.approved', $rows[0]->type);
        $this->assertSame('Story approved', $rows[0]->title);
        $this->assertSame(['story_id' => $reviewed->id], $rows[0]->data);
        $this->assertNull($rows[0]->campaign_run_id);
        $this->assertNull($rows[0]->read_at);
    }

    public function test_story_rejection_notifies_the_owner_with_the_reason_and_nobody_else(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner, ['status' => 'rejected', 'rejection_reason' => 'Internal reviewer note']);

        event(new StoryRejected($story));

        $notification = UserNotification::query()->where('user_id', $owner->id)->sole();
        $this->assertSame('story.rejected', $notification->type);
        $this->assertSame('Your story was not approved. Reason: Internal reviewer note', $notification->message);
        $this->assertSame(0, UserNotification::query()->where('user_id', '!=', $owner->id)->count());
    }

    public function test_reactions_notify_the_owner_never_the_actor_and_coalesce_while_unread(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $second = $this->member('boy');
        $story = $this->story($owner);
        Event::fake([MemberPageUpdated::class]);
        $react = fn (User $actor, string $emoji, bool $active = true) => $this->actingAs($actor)
            ->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => $emoji, 'active' => $active])->assertOk();

        $react($viewer, '🔥');
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy' && in_array('stories', $event->resources, true));
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $viewer->id && in_array('stories', $event->resources, true));
        $react($viewer, '😍');
        $react($viewer, '😍', false);
        $react($viewer, '🔥');
        $this->assertSame(1, $this->inbox($owner)->where('type', 'story.reaction')->count());
        $this->assertStringContainsString($viewer->name, $this->inbox($owner)->firstOrFail()->message);

        $react($second, '❤️');
        $this->assertSame(2, $this->inbox($owner)->count());

        // The owner reacting to their own story is not announced to anyone, including themselves.
        $before = UserNotification::query()->count();
        $this->actingAs($owner)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '🔥', 'active' => true])->assertOk()->json();
        $this->assertSame($before, UserNotification::query()->count());

        // Once the owner has read it, a fresh reaction from the same member can notify again.
        $this->inbox($owner)->update(['read_at' => now()]);
        $react($viewer, '😂');
        $this->assertSame(1, $this->inbox($owner)->whereNull('read_at')->count());
        $this->assertSame(3, $this->inbox($owner)->count());
    }

    public function test_removing_a_reaction_and_blocked_actors_produce_no_notification(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $story = $this->story($owner);

        $this->actingAs($viewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => null, 'active' => false])->assertOk();
        $this->assertSame(0, UserNotification::query()->count());

        $service = app(MemberNotificationService::class);
        UserInteraction::query()->create(['user_id' => $owner->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        $this->assertNull($service->notify($owner, 'T', 'M', 'x.y', [], null, $viewer));
        $this->assertNull($service->notify($viewer, 'T', 'M', 'x.y', [], null, $owner));
        $this->assertNull($service->notify($owner, 'T', 'M', 'x.y', [], null, $owner));
        $this->assertSame(0, UserNotification::query()->count());
    }

    public function test_new_profile_likes_and_interests_notify_the_target_and_refresh_the_inbox(): void
    {
        Event::fake([MemberPageUpdated::class]);
        $viewer = $this->member('boy');
        $target = $this->member('girl');
        $target->forceFill(['presence_status' => 'online'])->save();
        $profileKey = rtrim(strtr(Crypt::encryptString((string) $target->id), '+/', '-_'), '=');

        $this->actingAs($viewer)->putJson("/api/v1/home/active-profiles/{$profileKey}/like", ['active' => true])->assertOk();
        $this->putJson("/api/v1/home/active-profiles/{$profileKey}/like", ['active' => true])->assertOk();

        $this->assertSame(1, $this->inbox($target)->where('type', 'profile.like')->count());
        $this->assertSame(0, $this->inbox($viewer)->count());
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $target->id && in_array('notifications', $event->resources, true));

        $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'interest', 'active' => true])->assertOk();
        $this->assertSame(1, $this->inbox($target)->where('type', 'profile.interest')->count());
        $this->assertSame(2, $this->inbox($target)->count());

        $activeTarget = $this->member('girl');
        $activeTarget->forceFill(['presence_status' => 'online'])->save();
        $activeKey = rtrim(strtr(Crypt::encryptString((string) $activeTarget->id), '+/', '-_'), '=');
        $this->putJson("/api/v1/home/active-profiles/{$activeKey}/interest", ['active' => true])->assertOk();
        $this->assertSame(1, $this->inbox($activeTarget)->where('type', 'profile.interest')->count());
    }

    public function test_comments_notify_the_story_owner_but_not_the_owner_commenting_on_their_own_story(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $story = $this->story($owner);

        $this->actingAs($viewer)->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => '<i>Lovely</i> shot', 'idempotency_key' => 'c-1'])->assertCreated();
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => '<i>Lovely</i> shot', 'idempotency_key' => 'c-1'])->assertOk()->assertJsonPath('duplicate', true);
        $this->actingAs($owner)->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Thanks for the note', 'idempotency_key' => 'c-2'])->assertCreated();

        $notification = UserNotification::query()->sole();
        $this->assertSame($owner->id, $notification->user_id);
        $this->assertSame('story.comment', $notification->type);
        $this->assertStringContainsString('Lovely shot', $notification->message);
        $this->assertStringNotContainsString('<i>', $notification->message);
        $this->assertSame($story->id, $notification->data['story_id']);
    }

    public function test_replies_notify_the_parent_comment_author_and_the_owner_without_self_notifications(): void
    {
        $owner = $this->member('girl');
        $commenter = $this->member('boy');
        $replier = $this->member('boy');
        $story = $this->story($owner);
        $parent = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $commenter->id, 'body' => 'Parent']);
        $reply = fn (User $actor, string $key) => $this->actingAs($actor)
            ->postJson("/api/v1/home/stories/{$story->id}/comments/{$parent->id}/replies", ['body' => 'Reply '.$key, 'idempotency_key' => $key])->assertCreated();

        $reply($replier, 'r-1');
        $this->assertSame(1, $this->inbox($commenter)->where('type', 'story.reply')->count());
        $this->assertSame(1, $this->inbox($owner)->where('type', 'story.reply')->count());
        $this->assertSame(0, $this->inbox($replier)->count());

        // The parent author replying to themselves only notifies the owner.
        $reply($commenter, 'r-2');
        $this->assertSame(1, $this->inbox($commenter)->count());
        $this->assertSame(2, $this->inbox($owner)->count());

        // The owner replying notifies the parent author only.
        $reply($owner, 'r-3');
        $this->assertSame(2, $this->inbox($commenter)->count());
        $this->assertSame(2, $this->inbox($owner)->count());
        $this->assertStringContainsString('replied to your comment', $this->inbox($commenter)->latest('id')->firstOrFail()->message);
    }

    public function test_withdrawal_approval_and_rejection_notify_the_host_once(): void
    {
        $host = $this->member('girl');
        $approved = $this->withdrawal($host, 50_025);
        $rejected = $this->withdrawal($host, 10_000);
        $admin = $this->admin(['withdrawals.approve']);
        $service = app(WithdrawalReviewService::class);

        $service->transition(Request::create('/'), $admin, $approved, 'approved', 'Checked and approved by finance.');
        $service->transition(Request::create('/'), $admin, $rejected, 'rejected', 'Details do not match records.');
        try {
            $service->transition(Request::create('/'), $admin, $approved, 'rejected', 'Second review attempt.');
            $this->fail('A reviewed withdrawal must not transition again.');
        } catch (ValidationException) {
            // expected
        }

        $rows = $this->inbox($host)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['withdrawal.approved', 'withdrawal.rejected'], $rows->pluck('type')->all());
        $this->assertSame('Your withdrawal of INR 500.25 is now approved.', $rows[0]->message);
        $this->assertSame(['withdrawal_id' => $approved->id, 'link' => '/earnings'], $rows[0]->data);
        $this->assertStringNotContainsString('Details do not match', $rows[1]->message);
    }

    public function test_a_paid_coin_purchase_notifies_the_buyer_once_even_when_settled_twice(): void
    {
        $buyer = $this->member('boy');
        $package = CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $buyer->id, 'coin_package_id' => $package->id, 'package_name' => 'Starter', 'package_code' => 'STARTER',
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'k-0000000000001', 'provider' => 'razorpay', 'provider_order_id' => 'order_1', 'status' => 'created',
        ]);
        $service = app(CoinPurchaseService::class);

        $this->assertSame('paid', $service->settle($purchase, 'pay_1')->status);
        $service->settle($purchase, 'pay_1');

        $notification = UserNotification::query()->sole();
        $this->assertSame($buyer->id, $notification->user_id);
        $this->assertSame('110 coins successfully added to your wallet.', $notification->message);
        $this->assertSame('wallet.coins_added', $notification->type);
        $this->actingAs($buyer)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('data.0.title', 'Purchase successful')
            ->assertJsonPath('data.0.type', 'wallet.coins_added')
            ->assertJsonPath('data.0.data.coins', 110)
            ->assertJsonPath('meta.unread_count', 1);
    }

    public function test_nothing_is_stored_for_a_member_who_switched_in_app_notifications_off(): void
    {
        $member = $this->member('girl');
        $this->assertTrue((bool) $member->profile->notifications_enabled, 'Profiles start with notifications on.');

        app(MemberNotificationService::class)->notify($member, 'Hello', 'Body', 'test.event', ['a' => 1], 'once');
        $this->assertNull(app(MemberNotificationService::class)->notify($member, 'Hello', 'Body', 'test.event', [], 'once'));
        $this->assertSame(1, UserNotification::query()->where('user_id', $member->id)->count());

        $member->profile->forceFill(['notifications_enabled' => false])->save();
        $this->assertNull(app(MemberNotificationService::class)->notify($member, 'Missed call', 'Body', 'call.missed', [], 'call:1'));
        $this->assertSame(1, UserNotification::query()->where('user_id', $member->id)->count());

        $member->profile->forceFill(['notifications_enabled' => true])->save();
        $this->assertNotNull(app(MemberNotificationService::class)->notify($member, 'Missed call', 'Body', 'call.missed', [], 'call:2'));
    }

    private function inbox(User $user)
    {
        return UserNotification::query()->where('user_id', $user->id);
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function story(User $owner, array $attributes = []): Story
    {
        return Story::query()->create([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local'),
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
            ...$attributes,
        ]);
    }

    /** @param list<string> $permissions */
    private function admin(array $permissions = []): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Reviewer', 'email' => Str::random(8).'@example.test', 'password' => 'secret-password-1', 'is_active' => true]);
        $role = AdminRole::query()->create(['name' => 'Role '.Str::random(5), 'slug' => 'role-'.Str::random(8)]);
        foreach ($permissions as $slug) {
            $permission = AdminPermission::query()->firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => 'test']);
            $role->permissions()->attach($permission);
        }
        $admin->roles()->attach($role);

        return $admin;
    }

    private function withdrawal(User $host, int $amountMinor): WithdrawalRequest
    {
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $host->id, 'payout_account_id' => PayoutAccountFixture::verifiedFor($host->id), 'amount_minor' => $amountMinor, 'currency' => 'INR',
            'status' => 'pending', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return WithdrawalRequest::query()->findOrFail($id);
    }
}
