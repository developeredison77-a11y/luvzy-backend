<?php

namespace Tests\Feature\Admin;

use App\Events\MemberPageUpdated;
use App\Exceptions\Admin\StaleMemberEditException;
use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Admin\UserDisplayOrderService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CompletesWithdrawals;
use Tests\TestCase;

class AdminUserEditStaleGuardTest extends TestCase
{
    use CompletesWithdrawals;
    use RefreshDatabase;

    private const REASON = 'Correcting the member details per ticket.';

    private const STALE_MESSAGE = 'This member was changed by someone else while you were editing. The latest details are loaded; review and save again.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(HostCallPlanSeeder::class);
        $this->loginAs('operations-admin');
    }

    public function test_saving_only_bio_keeps_a_city_the_member_changed_meanwhile(): void
    {
        $girl = $this->girl();
        // The member moved city after the admin opened Edit.
        $girl->profile()->update(['city' => 'Mumbai']);

        $this->patch('/admin/users/'.$girl->id, ['bio' => 'New bio', 'expected' => ['bio' => 'Old bio'], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors()->assertSessionHas('success');

        $profile = $girl->fresh()->profile;
        $this->assertSame('New bio', $profile->bio);
        $this->assertSame('Mumbai', $profile->city);
        $audit = AdminAuditLog::query()->where('action', 'users.updated')->latest('id')->firstOrFail();
        $this->assertSame(['profile.bio'], $audit->after_values['changed_fields']);
    }

    public function test_a_stale_city_redirects_to_edit_with_the_error_and_writes_nothing(): void
    {
        $girl = $this->girl();
        $girl->profile()->update(['city' => 'Mumbai']);

        $this->patch('/admin/users/'.$girl->id.'?search=ava&per_page=25', ['city' => 'Delhi', 'bio' => 'Changed', 'expected' => ['city' => 'Pune', 'bio' => 'Old bio'], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.edit', $girl).'?search=ava&per_page=25')
            ->assertSessionHas('error', self::STALE_MESSAGE);

        $profile = $girl->fresh()->profile;
        $this->assertSame('Mumbai', $profile->city);
        $this->assertSame('Old bio', $profile->bio);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.updated')->count());
        $this->assertSame(0, HostCallPlanSelection::query()->count());
    }

    public function test_a_stale_plan_writes_nothing(): void
    {
        $standard = $this->plan('standard');
        $premium = $this->plan('premium');
        $girl = $this->girl(['host_call_plan_id' => $standard->id]);

        // The admin's form loaded no plan, but the member has since picked Standard.
        $this->patch('/admin/users/'.$girl->id, ['host_call_plan_id' => $premium->id, 'expected' => ['host_call_plan_id' => ''], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.edit', $girl))->assertSessionHas('error', self::STALE_MESSAGE);

        $this->assertSame($standard->id, $girl->fresh()->host_call_plan_id);
        $this->assertSame(0, HostCallPlanSelection::query()->count());
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.updated')->count());
    }

    public function test_a_paid_host_without_a_stored_plan_matches_the_default_plan_the_form_showed(): void
    {
        $default = $this->plan('friendly');
        $premium = $this->plan('premium');
        $girl = $this->girl(['is_paid_host' => true]);
        $this->withdrawal($girl, 5_000_000); // ₹50,000 of completed withdrawals unlocks Premium

        $this->patch('/admin/users/'.$girl->id, ['host_call_plan_id' => $premium->id, 'expected' => ['host_call_plan_id' => (string) $default->id], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame($premium->id, $girl->fresh()->host_call_plan_id);
        $this->assertSame(1, HostCallPlanSelection::query()->count());
    }

    public function test_saving_only_bio_for_a_paid_host_without_a_plan_creates_no_plan_selection(): void
    {
        $girl = $this->girl(['is_paid_host' => true]);

        $this->patch('/admin/users/'.$girl->id, ['bio' => 'Hello there', 'expected' => ['bio' => 'Old bio'], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors();

        $this->assertNull($girl->fresh()->host_call_plan_id);
        $this->assertSame(0, HostCallPlanSelection::query()->count());
    }

    public function test_booleans_and_blank_values_compare_correctly(): void
    {
        $girl = $this->girl(['chat_enabled' => false, 'video_call_enabled' => true]);
        $girl->profile()->update(['occupation' => null]);

        $this->patch('/admin/users/'.$girl->id, [
            'chat_enabled' => '1', 'video_call_enabled' => '0', 'occupation' => 'Designer',
            'expected' => ['chat_enabled' => '0', 'video_call_enabled' => '1', 'occupation' => ''],
            'reason' => self::REASON,
        ])->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors();

        $fresh = $girl->fresh();
        $this->assertTrue($fresh->chat_enabled);
        $this->assertFalse($fresh->video_call_enabled);
        $this->assertSame('Designer', $fresh->profile->occupation);

        // Now the stored switch is "1": expecting "0" is stale.
        $this->patch('/admin/users/'.$girl->id, ['chat_enabled' => '0', 'expected' => ['chat_enabled' => '0'], 'reason' => self::REASON])
            ->assertSessionHas('error', self::STALE_MESSAGE);
        $this->assertTrue($girl->fresh()->chat_enabled);
    }

    public function test_a_save_with_only_a_reason_keeps_the_no_changes_error(): void
    {
        $girl = $this->girl();
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/users/'.$girl->id, ['reason' => self::REASON])
            ->assertSessionHasErrors(['name' => 'No changes were made.'])
            ->assertSessionMissing('success');

        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.updated')->count());
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_a_stale_save_deletes_the_uploaded_image(): void
    {
        Storage::fake('local');
        $girl = $this->girl();
        $girl->profile()->update(['city' => 'Mumbai']);

        $this->patch('/admin/users/'.$girl->id, [
            'city' => 'Delhi', 'expected' => ['city' => 'Pune'], 'reason' => self::REASON,
            'profile_image' => UploadedFile::fake()->image('face.jpg', 300, 300),
        ])->assertSessionHas('error', self::STALE_MESSAGE);

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull($girl->fresh()->profile_image_path);
    }

    public function test_a_stale_display_position_is_refused(): void
    {
        $girl = $this->girl();
        DB::table('users')->where('id', $girl->id)->update(['order_number' => 77]);

        $this->patch('/admin/users/'.$girl->id, ['display_position' => 5, 'expected' => ['display_position' => '30'], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.edit', $girl))->assertSessionHas('error', self::STALE_MESSAGE);
        $this->assertSame(77, (int) $girl->fresh()->order_number);

        $this->patch('/admin/users/'.$girl->id, ['display_position' => 5, 'expected' => ['display_position' => '77'], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors();
        $this->assertSame(5, (int) $girl->fresh()->order_number);
    }

    public function test_the_position_is_compared_again_under_the_lock_in_the_service(): void
    {
        $girl = $this->girl();
        DB::table('users')->where('id', $girl->id)->update(['order_number' => 77]);
        $admin = AdminUser::query()->firstOrFail();

        try {
            app(UserDisplayOrderService::class)->setPosition(Request::create('/'), $admin, $girl, 5, self::REASON, 30);
            $this->fail('A moved position must be stale.');
        } catch (StaleMemberEditException $exception) {
            $this->assertSame(['display_position'], $exception->fields);
        }
        $this->assertSame(77, (int) $girl->fresh()->order_number);

        $this->assertSame(['from' => 77, 'to' => 5], app(UserDisplayOrderService::class)->setPosition(Request::create('/'), $admin, $girl, 5, self::REASON, 77));
    }

    public function test_a_city_ending_in_invisible_characters_is_not_falsely_stale(): void
    {
        foreach (["\u{00A0}", "\u{200B}", "\u{FEFF}"] as $suffix) {
            $girl = $this->girl();
            $girl->profile()->update(['city' => 'Pune'.$suffix]);

            $this->patch('/admin/users/'.$girl->id, ['bio' => 'New bio', 'city' => 'Pune', 'expected' => ['city' => 'Pune', 'bio' => 'Old bio'], 'reason' => self::REASON])
                ->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertSame('New bio', $girl->fresh()->profile->bio);
        }
    }

    public function test_unknown_expected_keys_are_rejected(): void
    {
        $girl = $this->girl();

        $this->patchJson('/admin/users/'.$girl->id, ['bio' => 'x', 'expected' => ['email' => 'a'], 'reason' => self::REASON])
            ->assertUnprocessable()->assertJsonValidationErrors('expected');
    }

    public function test_a_successful_edit_tells_the_members_own_devices(): void
    {
        $premium = $this->plan('premium');
        $girl = $this->girl();
        $this->withdrawal($girl, 5_000_000); // ₹50,000 of completed withdrawals unlocks Premium
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/users/'.$girl->id, ['bio' => 'Fresh bio', 'reason' => self::REASON])->assertSessionHasNoErrors();
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->resources === ['account', 'profile']);

        $this->patch('/admin/users/'.$girl->id, ['host_call_plan_id' => $premium->id, 'reason' => self::REASON])->assertSessionHasNoErrors();
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->resources === ['account', 'profile', 'earnings']);
    }

    /** @param array<string, mixed> $attributes */
    private function girl(array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true]);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Pune', 'bio' => 'Old bio']);

        return $user;
    }

    private function plan(string $slug): HostCallPlan
    {
        return HostCallPlan::query()->where('slug', $slug)->firstOrFail();
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Admin Test',
            'email' => $roleSlug.'@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
