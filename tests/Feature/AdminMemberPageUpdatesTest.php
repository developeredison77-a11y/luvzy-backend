<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Services\Admin\AdminMemberPageUpdates;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

final class AdminMemberPageUpdatesTest extends TestCase
{
    public function test_presence_and_profile_changes_notify_the_opposite_account_type(): void
    {
        Event::fake([MemberPageUpdated::class]);

        app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'girl');

        Event::assertDispatchedTimes(MemberPageUpdated::class, 1);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0
            && $event->audienceRole === 'boy'
            && $event->resources === ['home', 'presence', 'profiles', 'profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'stories', 'spotlight']
        );
    }

    public function test_account_type_change_notifies_both_affected_audiences_once(): void
    {
        Event::fake([MemberPageUpdated::class]);

        app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'boy');

        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->audienceRole === 'boy');
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->audienceRole === 'girl');
    }

    public function test_profiles_without_a_member_account_type_do_not_broadcast(): void
    {
        Event::fake([MemberPageUpdated::class]);

        app(AdminMemberPageUpdates::class)->broadcastForAccountTypes(null, null);

        Event::assertNotDispatched(MemberPageUpdated::class);
    }
}
