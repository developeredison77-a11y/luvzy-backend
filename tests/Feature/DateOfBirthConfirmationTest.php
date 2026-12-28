<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Admin\AdminMfaService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Owner decision D5: an admin edit does not confirm a birth date; confirmation is explicit and audited. */
final class DateOfBirthConfirmationTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_a_birth_date_saved_without_a_source_is_unconfirmed(): void
    {
        $this->confirmTestBirthDates = false;
        $member = $this->member('1994-01-01');
        $member->profile()->first()->update(['date_of_birth' => '1993-01-01']);

        $this->assertNull($member->profile()->first()->date_of_birth_confirmed_at);
        $this->assertSame('required', $member->fresh()->ageCheck());
    }

    public function test_a_member_profile_edit_of_the_birth_date_is_confirmed_as_the_members(): void
    {
        $this->confirmTestBirthDates = false;
        $member = $this->member('1994-01-01');
        Sanctum::actingAs($member, ['*']);

        $this->patchJson('/api/v1/home/profile', ['date_of_birth' => '1991-01-01', 'city' => 'Kochi'])->assertOk();

        $profile = $member->profile()->first();
        $this->assertSame('1991-01-01', $profile->date_of_birth->toDateString());
        $this->assertNotNull($profile->date_of_birth_confirmed_at);
        $this->assertSame(UserProfile::DOB_SOURCE_MEMBER, $profile->date_of_birth_confirmation_source);
    }

    public function test_a_member_cannot_edit_an_admin_set_birth_date(): void
    {
        $this->confirmTestBirthDates = false;
        foreach ([UserProfile::DOB_SOURCE_ADMIN, UserProfile::DOB_SOURCE_ADMIN_EDIT] as $source) {
            $member = $this->member('1994-01-01');
            // Confirmed for both sources, so the member gets past the adult gate and reaches the lock itself.
            $member->profile()->first()->confirmBirthDate($source)->save();
            Sanctum::actingAs($member->fresh(), ['*']);

            $this->patchJson('/api/v1/home/profile', ['date_of_birth' => '1991-01-01', 'city' => 'Kochi'])
                ->assertUnprocessable()->assertJsonPath('errors.date_of_birth.0', __('profile.dob.admin_locked'));
            $this->assertSame('1994-01-01', $member->profile()->first()->date_of_birth->toDateString(), $source);
        }
    }

    public function test_an_admin_edit_waits_for_confirmation_and_the_member_cannot_override_it(): void
    {
        $member = $this->member('1994-01-01');
        $this->adminEdit($member, '1993-05-05');

        $profile = $member->profile()->first();
        $this->assertNull($profile->date_of_birth_confirmed_at);
        $this->assertSame(UserProfile::DOB_SOURCE_ADMIN_EDIT, $profile->date_of_birth_confirmation_source);
        $this->assertSame('required', $member->fresh()->ageCheck());

        $audit = AdminAuditLog::query()->where('action', 'users.updated')->sole();
        $this->assertSame('1994-01-01', $audit->before_values['date_of_birth']);
        $this->assertNotNull($audit->before_values['date_of_birth_confirmed_at']);
        $this->assertSame('member', $audit->before_values['date_of_birth_confirmation_source']);
        $this->assertSame('1993-05-05', $audit->after_values['date_of_birth']);
        $this->assertNull($audit->after_values['date_of_birth_confirmed_at']);
        $this->assertSame('admin_edit', $audit->after_values['date_of_birth_confirmation_source']);

        Sanctum::actingAs($member->fresh(), ['*']);
        $this->postJson('/api/v1/profile/date-of-birth', ['date_of_birth' => '1990-01-01'])
            ->assertConflict()->assertJsonPath('code', 'date_of_birth_under_review');
        $this->assertSame('1993-05-05', $member->profile()->first()->date_of_birth->toDateString());
    }

    public function test_admin_confirmation_is_audited_and_locks_the_date(): void
    {
        $member = $this->member('1994-01-01');
        $admin = $this->adminEdit($member, '1993-05-05');

        $this->confirm($member, '1993-05-05', 'bad')->assertSessionHasErrors('reason');
        $this->confirm($member, '1990-01-01', 'Checked ID card')->assertSessionHasErrors('date_of_birth');
        $this->confirm($member, '1993-05-05', 'Checked ID card')->assertSessionHasNoErrors();

        $profile = $member->profile()->first();
        $this->assertNotNull($profile->date_of_birth_confirmed_at);
        $this->assertSame($admin->id, (int) $profile->date_of_birth_confirmed_by);
        $this->assertSame(UserProfile::DOB_SOURCE_ADMIN, $profile->date_of_birth_confirmation_source);
        $this->assertNull($member->fresh()->ageCheck());

        $audit = AdminAuditLog::query()->where('action', 'users.date_of_birth_confirmed')->sole();
        $this->assertSame('Checked ID card', $audit->reason);
        $this->assertNull($audit->before_values['date_of_birth_confirmed_at']);
        $this->assertSame('admin', $audit->after_values['date_of_birth_confirmation_source']);

        Sanctum::actingAs($member->fresh(), ['*']);
        $this->patchJson('/api/v1/home/profile', ['date_of_birth' => '1991-01-01', 'city' => 'Kochi'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_of_birth');
    }

    public function test_confirmation_needs_permission_recent_mfa_and_a_date(): void
    {
        $member = $this->member(null);
        $this->adminLogin('operations-admin');
        $this->confirm($member, null, 'Checked ID card')->assertSessionHasErrors('date_of_birth');

        config(['admin.mfa.enforced' => true]);
        $this->withSession([AdminMfaService::SESSION_VERIFIED_AT => now()->subDay()->timestamp]);
        $response = $this->confirm($member, null, 'Checked ID card');
        $this->assertStringContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'));

        $this->adminLogin('customer-support');
        $this->confirm($member, null, 'Checked ID card')->assertForbidden();
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.date_of_birth_confirmed')->count());
    }

    public function test_admin_edit_and_under_18_confirmation_end_the_members_call(): void
    {
        $this->bootCallFixtures();
        $tooYoung = now('Asia/Kolkata')->subYears(16)->toDateString();
        foreach (['admin_edit', 'confirm'] as $case) {
            $caller = $this->boy(500);
            $call = $this->answeredCall($caller, $this->girl(), 'video', 'call-key-'.$case);

            if ($case === 'admin_edit') {
                $this->adminEdit($caller, '1993-05-05');
            } else {
                // An unconfirmed under-18 date saved while the member is in the call.
                DB::table('user_profiles')->where('user_id', $caller->id)->update(['date_of_birth' => $tooYoung, 'date_of_birth_confirmed_at' => null]);
                $this->adminLogin('operations-admin');
                $this->confirm($caller, $tooYoung, 'Checked ID card')->assertSessionHasNoErrors();
                $this->assertSame('restricted', $caller->fresh()->ageCheck());
            }

            $this->assertNotContains($call->fresh()->status, CallSession::ACTIVE_STATUSES, $case);
        }
    }

    public function test_an_under_18_answer_logs_the_fact_without_the_date(): void
    {
        $member = $this->member(null);
        Log::spy();
        Sanctum::actingAs($member, ['*']);
        $tooYoung = now('Asia/Kolkata')->subYears(16)->toDateString();

        $this->postJson('/api/v1/profile/date-of-birth', ['date_of_birth' => $tooYoung])->assertUnprocessable();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'under_18_date_submitted'
            && $context['user_id'] === $member->id && ! str_contains(json_encode($context), $tooYoung))->once();
        $this->assertNull($member->profile()->first()->date_of_birth);
    }

    public function test_a_future_or_invalid_date_is_not_logged_as_under_18(): void
    {
        $member = $this->member(null);
        Log::spy();
        Sanctum::actingAs($member, ['*']);

        foreach (['not-a-date', now('Asia/Kolkata')->addYear()->toDateString()] as $value) {
            $this->postJson('/api/v1/profile/date-of-birth', ['date_of_birth' => $value])->assertUnprocessable();
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_backfill_skips_unknown_creation_times_and_either_placeholder(): void
    {
        $createdAt = '2026-03-10 08:00:00';
        $cases = [
            'real' => ['1994-06-15', $createdAt, $createdAt],
            'user_placeholder' => ['2008-01-01', $createdAt, '2027-01-05 08:00:00'],
            'profile_placeholder' => ['2009-01-01', $createdAt, '2027-01-05 08:00:00'],
            'no_user_created_at' => ['1994-06-15', null, $createdAt],
        ];
        $ids = [];
        foreach ($cases as $key => [$birthDate, $userCreated, $profileCreated]) {
            $member = $this->member($birthDate);
            DB::table('users')->where('id', $member->id)->update(['created_at' => $userCreated]);
            DB::table('user_profiles')->where('user_id', $member->id)->update(['created_at' => $profileCreated]);
            $ids[$key] = $member->id;
        }
        $migration = require database_path('migrations/2026_12_28_000007_add_date_of_birth_confirmed_at_to_user_profiles.php');
        $migration->down();
        $migration->up();

        foreach ($ids as $key => $id) {
            $row = DB::table('user_profiles')->where('user_id', $id)->first();
            $this->assertSame($key === 'real' ? 'backfill' : null, $row->date_of_birth_confirmation_source, $key);
            $this->assertSame($key === 'real', $row->date_of_birth_confirmed_at !== null, $key);
        }
    }

    private function member(?string $birthDate): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $profile = $user->profile()->make(['account_type' => 'boy', 'date_of_birth' => $birthDate, 'city' => 'Kochi']);
        if ($birthDate !== null) {
            $profile->confirmBirthDate(UserProfile::DOB_SOURCE_MEMBER);
        }
        $profile->save();

        return $user->fresh();
    }

    private function adminLogin(string $role): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => $role,
            'email' => $role.uniqid().'@example.test',
            'password' => Hash::make('A-strong-test-password-123!'),
            'is_active' => true,
        ]);
        $admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()->subDay()])->save();
        $admin->roles()->attach(AdminRole::query()->where('slug', $role)->firstOrFail());
        $admin = $admin->fresh();
        $this->actingAsAdmin($admin)->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => now()->timestamp,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($admin),
        ]);

        return $admin;
    }

    private function adminEdit(User $member, string $birthDate): AdminUser
    {
        $admin = $this->adminLogin('operations-admin');
        $this->patch('/admin/users/'.$member->id, ['date_of_birth' => $birthDate, 'reason' => 'Correction requested by member'])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.users.show', $member->id));

        return $admin;
    }

    private function confirm(User $member, ?string $birthDate, string $reason): TestResponse
    {
        return $this->from('/admin/users/'.$member->id)
            ->patch('/admin/users/'.$member->id.'/date-of-birth-confirmation', ['date_of_birth' => $birthDate, 'reason' => $reason]);
    }
}
