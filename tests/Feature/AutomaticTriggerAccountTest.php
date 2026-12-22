<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendNotificationPush;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationOverride;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Notifications\NotificationPushPayload;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PayoutAccountFixture;
use Tests\TestCase;

/** Trigger wiring: Withdrawal Update (WithdrawalReviewService) and Account Verification (admin verification toggle). */
final class AutomaticTriggerAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.legacy_email_auth_enabled' => true, 'services.fcm.enabled' => true]);
        $this->seed([AdminAccessSeeder::class, NotificationTemplateSeeder::class]);
        Queue::fake();
    }

    public function test_a_reviewed_withdrawal_notifies_the_host_once_with_the_amount_in_the_inbox_only(): void
    {
        $host = $this->member('girl');
        $this->device($host);
        $withdrawal = $this->withdrawal($host, 50_025);
        $service = app(WithdrawalReviewService::class);

        $service->transition(Request::create('/'), $this->reviewer(), $withdrawal, 'approved', 'Checked and approved by finance.');

        $row = UserNotification::query()->where('user_id', $host->id)->sole();
        $this->assertSame('withdrawal.approved', $row->type);
        $this->assertSame('withdrawal_update', $row->template_key);
        $this->assertSame('Your withdrawal of INR 500.25 is now approved.', $row->message);
        $this->assertSame('withdrawal:'.$withdrawal->id.':approved', $row->dedupe_key);
        $this->assertSame('/earnings', $row->data['link']);

        $delivery = NotificationDelivery::query()->where('user_id', $host->id)->sole();
        $this->assertSame('queued', $delivery->push_status);
        Queue::assertPushed(SendNotificationPush::class, 1);
        $payload = json_encode(app(NotificationPushPayload::class)->forDelivery($delivery, $row, true), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('500', $payload);
        $this->assertStringNotContainsString('approved', $payload);
    }

    /** @return array<string, array{0: callable(self): void, 1: string}> */
    public static function disabledWithdrawal(): array
    {
        return [
            'master off' => [fn (self $t) => NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save(), 'master_off'],
            'type off' => [fn (self $t) => $t->template('withdrawal_update')->update(['enabled' => false]), 'type_off'],
            'girls only off' => [fn (self $t) => $t->template('withdrawal_update')->update(['girls_enabled' => false]), 'audience_off'],
            'user override' => [fn (self $t) => UserNotificationOverride::query()->create(['user_id' => $t->host->id, 'template_key' => 'withdrawal_update', 'enabled' => false]), 'user_override'],
        ];
    }

    public ?User $host = null;

    #[DataProvider('disabledWithdrawal')]
    public function test_a_disabled_withdrawal_update_is_skipped_with_the_recorded_reason(callable $disable, string $reason): void
    {
        $this->host = $this->member('girl');
        $disable($this);

        app(WithdrawalReviewService::class)->transition(Request::create('/'), $this->reviewer(), $this->withdrawal($this->host, 10_000), 'rejected', 'Details do not match records.');

        $this->assertSame(0, UserNotification::query()->where('user_id', $this->host->id)->count());
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $this->host->id)->where('template_key', 'withdrawal_update')->where('skip_reason', $reason)->exists());
        Queue::assertNotPushed(SendNotificationPush::class);
    }

    public function test_master_off_beats_an_enabling_override(): void
    {
        $host = $this->member('girl');
        UserNotificationOverride::query()->create(['user_id' => $host->id, 'template_key' => 'withdrawal_update', 'enabled' => true]);
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();

        app(WithdrawalReviewService::class)->transition(Request::create('/'), $this->reviewer(), $this->withdrawal($host, 10_000), 'rejected', 'Details do not match records.');

        $this->assertSame(0, UserNotification::query()->where('user_id', $host->id)->count());
        $this->assertSame('master_off', NotificationDelivery::query()->where('user_id', $host->id)->sole()->skip_reason);
    }

    public function test_verifying_and_unverifying_notifies_boys_and_girls_every_time(): void
    {
        $girl = $this->member('girl', false);
        $boy = $this->member('boy', false);
        $this->device($girl);
        $this->loginAdmin();

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Photos match the profile.'])->assertRedirect();
        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => true, 'reason' => 'Checked the account by hand.'])->assertRedirect();

        foreach ([$girl, $boy] as $member) {
            $row = UserNotification::query()->where('user_id', $member->id)->sole();
            $this->assertSame('account.verified', $row->type);
            $this->assertSame('account_verification', $row->template_key);
            $this->assertSame('Your verification status is now verified.', $row->message);
        }
        $this->assertSame('queued', NotificationDelivery::query()->where('user_id', $girl->id)->sole()->push_status);

        // Removal: the member is signed out and her devices are gone, so the push is recorded as skipped (no_device).
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Photos no longer match.'])->assertRedirect();
        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => false, 'reason' => 'Account failed a second check.'])->assertRedirect();

        foreach ([$girl, $boy] as $member) {
            $this->assertSame(2, UserNotification::query()->where('user_id', $member->id)->count());
            $removed = UserNotification::query()->where('user_id', $member->id)->where('type', 'account.unverified')->sole();
            $this->assertSame('Your verification status is now not verified.', $removed->message);
        }
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $girl->id)->where('push_status', 'skipped')->where('skip_reason', 'no_device')->exists());
        $this->assertSame(0, PushDevice::query()->where('user_id', $girl->id)->count());
    }

    public function test_without_a_seeded_template_removing_verification_uses_its_own_wording(): void
    {
        NotificationTemplate::withTrashed()->forceDelete();
        $girl = $this->member('girl', true);
        $this->loginAdmin();

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Photos no longer match.'])->assertRedirect();

        $row = UserNotification::query()->where('user_id', $girl->id)->where('type', 'account.unverified')->sole();
        $this->assertSame('Your verification was removed', $row->title);
        $this->assertStringNotContainsString('welcome', strtolower($row->message));
    }

    public function test_a_repeated_identical_verification_change_notifies_nobody(): void
    {
        $girl = $this->member('girl', true);
        $this->loginAdmin();

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Approving it a second time.'])->assertRedirect();

        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->count());
    }

    public function test_verification_notifications_respect_boys_only_and_girls_only_switches(): void
    {
        $girl = $this->member('girl', false);
        $boy = $this->member('boy', false);
        $this->template('account_verification')->update(['boys_enabled' => false]);
        $this->loginAdmin();

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Photos match the profile.'])->assertRedirect();
        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => true, 'reason' => 'Checked the account by hand.'])->assertRedirect();

        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $boy->id)->count());
        $this->assertSame('audience_off', NotificationDelivery::query()->where('user_id', $boy->id)->sole()->skip_reason);

        $this->template('account_verification')->update(['boys_enabled' => true, 'girls_enabled' => false]);
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Photos no longer match.'])->assertRedirect();
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->count());
        $this->assertSame('audience_off', NotificationDelivery::query()->where('user_id', $girl->id)->where('skip_reason', 'audience_off')->sole()->skip_reason);
    }

    public function test_type_off_and_user_override_skip_the_verification_notification(): void
    {
        $girl = $this->member('girl', false);
        $other = $this->member('girl', false);
        $this->loginAdmin();

        UserNotificationOverride::query()->create(['user_id' => $girl->id, 'template_key' => 'account_verification', 'enabled' => false]);
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Photos match the profile.'])->assertRedirect();
        $this->assertSame('user_override', NotificationDelivery::query()->where('user_id', $girl->id)->sole()->skip_reason);

        $this->template('account_verification')->update(['enabled' => false]);
        $this->patch('/admin/users/'.$other->id.'/verification', ['is_verified' => true, 'reason' => 'Photos match the profile.'])->assertRedirect();
        $this->assertSame('type_off', NotificationDelivery::query()->where('user_id', $other->id)->sole()->skip_reason);
        $this->assertSame(0, UserNotification::query()->count());
    }

    public function template(string $key): NotificationTemplate
    {
        return NotificationTemplate::query()->where('key', $key)->firstOrFail();
    }

    private function reviewer(): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Reviewer', 'email' => Str::random(8).'@example.test', 'password' => 'secret-password-1', 'is_active' => true]);
        $role = AdminRole::query()->create(['name' => 'Role '.Str::random(5), 'slug' => 'role-'.Str::random(8)]);
        $permission = AdminPermission::query()->firstOrCreate(['slug' => 'withdrawals.approve'], ['name' => 'withdrawals.approve', 'module' => 'test']);
        $role->permissions()->attach($permission);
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

    private function loginAdmin(): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Trigger Admin', 'email' => 'super-admin@trigger.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    private function device(User $user): PushDevice
    {
        $token = $user->createToken('app')->accessToken;

        return PushDevice::query()->create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_pad((string) $user->id, 20, 'A'), 'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }

    private function member(string $type, bool $verified = true): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => $verified])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->fresh();
    }
}
