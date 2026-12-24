<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Services\Legal\LegalDocumentService;
use App\Services\Wallet\MemberWalletService;
use Database\Factories\UserFactory;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Hosts (girls) must accept the current Host Terms & Conditions; the acceptance is recorded and enforced server-side. */
final class HostTermsAcceptanceTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const VERSION = '2026-12-22';

    private const LOCKED_MESSAGE = 'Please accept the current Host Terms & Conditions to continue.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.legacy_email_auth_enabled' => true]);
        $this->seed(AdminAccessSeeder::class);
        $this->bootCallFixtures();
        RateLimiter::clear('host-terms-accept');
    }

    // ---------------------------------------------------------------- recording

    public function test_a_pending_girl_accepts_and_the_evidence_is_recorded(): void
    {
        $this->actAsAppClient = false; // the evidence records the website channel
        $girl = $this->member('girl', false);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($girl)
            ->withHeaders(['User-Agent' => 'LuvzyWeb/1.0 (Test)'])
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])
            ->assertOk()
            ->assertJsonPath('host_terms', [
                'status' => 'accepted',
                'current_version' => self::VERSION,
                'accepted_version' => self::VERSION,
                'accepted_at' => now()->toIso8601String(),
            ]);

        $row = UserAgreementAcceptance::query()->where('user_id', $girl->id)->sole();
        $this->assertSame('host_terms', $row->agreement);
        $this->assertSame(self::VERSION, $row->version);
        $this->assertSame(config('legal.host_terms.sha256'), $row->document_sha256);
        $this->assertSame('203.0.113.7', $row->ip_address);
        $this->assertSame('LuvzyWeb/1.0 (Test)', $row->user_agent);
        $this->assertSame('website', $row->channel);
        $this->assertTrue($row->accepted_at->equalTo(now()));
        $this->assertFalse((bool) $girl->fresh()->is_verified, 'Accepting never verifies her.');

        Event::assertDispatched(MemberPageUpdated::class, static fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && $event->resources === ['account']);
    }

    public function test_the_channel_is_app_for_a_token_request(): void
    {
        $girl = $this->member('girl', false);
        $token = $girl->createToken('luvzy-mobile')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        $this->assertSame('app', UserAgreementAcceptance::query()->where('user_id', $girl->id)->value('channel'));
    }

    public function test_a_long_user_agent_is_truncated(): void
    {
        $girl = $this->member('girl', false);

        $this->actingAs($girl)->withHeaders(['User-Agent' => str_repeat('a', 900)])
            ->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        $this->assertSame(500, mb_strlen((string) UserAgreementAcceptance::query()->where('user_id', $girl->id)->value('user_agent')));
    }

    public function test_accepting_again_is_a_no_op_that_returns_the_same_status(): void
    {
        $girl = $this->member('girl', false);
        $first = $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk()->json('host_terms');
        $id = UserAgreementAcceptance::query()->where('user_id', $girl->id)->value('id');

        $this->travel(5)->minutes();
        Event::fake([MemberPageUpdated::class]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($girl)->withHeaders(['User-Agent' => 'Other/2.0'])
            ->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])
            ->assertOk()->assertJsonPath('host_terms', $first);

        $this->assertSame(1, UserAgreementAcceptance::query()->where('user_id', $girl->id)->count());
        $row = UserAgreementAcceptance::query()->where('user_id', $girl->id)->sole();
        $this->assertSame($id, $row->id);
        $this->assertNotSame('Other/2.0', $row->user_agent, 'The first record is kept as it was.');
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_a_concurrent_duplicate_insert_returns_the_existing_record(): void
    {
        $girl = $this->member('girl', false);
        // Simulates the loser of a race: the pre-check finds nothing, then another request inserts first.
        $raced = false;
        UserAgreementAcceptance::creating(function () use ($girl, &$raced): void {
            if ($raced) {
                return;
            }
            $raced = true;
            DB::table('user_agreement_acceptances')->insert([
                'user_id' => $girl->id, 'agreement' => 'host_terms', 'version' => self::VERSION, 'accepted_at' => now(),
                'channel' => 'app', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])
            ->assertOk()->assertJsonPath('host_terms.status', 'accepted');

        $this->assertTrue($raced);
        $this->assertSame(1, UserAgreementAcceptance::query()->where('user_id', $girl->id)->count());
        $this->assertSame('app', UserAgreementAcceptance::query()->where('user_id', $girl->id)->value('channel'));
    }

    public function test_a_stale_version_is_refused_with_the_current_one(): void
    {
        $girl = $this->member('girl', false);

        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => '2025-01-01', 'accepted' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', 'host_terms_outdated')
            ->assertJsonPath('current_version', self::VERSION);

        $this->assertSame(0, UserAgreementAcceptance::query()->count());
    }

    public function test_the_checkbox_and_version_are_required(): void
    {
        $girl = $this->member('girl', false);
        $this->actingAs($girl);

        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION])->assertUnprocessable()->assertJsonValidationErrors('accepted');
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => false])->assertUnprocessable()->assertJsonValidationErrors('accepted');
        $this->postJson('/api/v1/host-terms/acceptance', ['accepted' => true])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => str_repeat('1', 41), 'accepted' => true])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => ['x'], 'accepted' => true])->assertUnprocessable()->assertJsonValidationErrors('version');

        $this->assertSame(0, UserAgreementAcceptance::query()->count());
    }

    public function test_a_signed_out_visitor_cannot_accept(): void
    {
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertUnauthorized();
    }

    public function test_a_suspended_member_cannot_accept(): void
    {
        $girl = $this->member('girl', false);
        $girl->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertUnauthorized();
        $this->assertSame(0, UserAgreementAcceptance::query()->count());
    }

    public function test_a_boy_cannot_accept_and_his_payload_has_no_host_terms(): void
    {
        $boy = $this->member('boy', true);

        $this->actingAs($boy)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])
            ->assertForbidden()->assertJsonPath('code', 'host_terms_not_applicable');
        $this->assertSame(0, UserAgreementAcceptance::query()->count());

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.host_terms', null)->assertJsonPath('user.verification_status', 'verified');
        $this->getJson('/api/v1/app/auth/me')->assertOk()->assertJsonPath('user.host_terms', null);
    }

    public function test_acceptance_rows_are_append_only(): void
    {
        $girl = $this->member('girl', false);
        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $row = UserAgreementAcceptance::query()->sole();

        $this->expectException(LogicException::class);
        $row->forceFill(['version' => '2099-01-01'])->save();
    }

    public function test_acceptance_rows_cannot_be_deleted_through_the_model(): void
    {
        $girl = $this->member('girl', false);
        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        try {
            UserAgreementAcceptance::query()->sole()->delete();
            $this->fail('Deleting an acceptance must be refused.');
        } catch (LogicException) {
            $this->assertSame(1, UserAgreementAcceptance::query()->count());
        }
    }

    // ---------------------------------------------------------------- payloads

    public function test_the_payload_goes_from_required_to_accepted(): void
    {
        $girl = $this->member('girl', true);

        $this->actingAs($girl)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.host_terms', [
            'status' => 'required', 'current_version' => self::VERSION, 'accepted_version' => null, 'accepted_at' => null,
        ]);
        $this->getJson('/api/v1/app/auth/me')->assertOk()->assertJsonPath('user.host_terms.status', 'required');

        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('user.host_terms.status', 'accepted')
            ->assertJsonPath('user.host_terms.accepted_version', self::VERSION)
            ->assertJsonPath('user.host_terms.accepted_at', now()->toIso8601String());
    }

    public function test_registration_and_otp_responses_carry_host_terms(): void
    {
        $registration = [
            'name' => 'Terms Member', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
            'date_of_birth' => '1995-01-01', 'city' => 'Kochi', 'adult_consent' => true,
        ];

        $this->postJson('/api/v1/auth/register', $registration + ['email' => 'girl-terms@example.test', 'account_type' => 'girl'])->assertCreated()
            ->assertJsonPath('user.host_terms.status', 'required')->assertJsonPath('user.verification_status', 'pending');
        $this->postJson('/api/v1/auth/register', $registration + ['email' => 'boy-terms@example.test', 'account_type' => 'boy'])->assertCreated()
            ->assertJsonPath('user.host_terms', null);
    }

    public function test_the_payload_reports_an_older_acceptance_after_a_version_bump(): void
    {
        $girl = $this->member('girl', true, accepted: true);
        config(['legal.host_terms.version' => '2027-02-01']);

        $this->actingAs($girl)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.host_terms', [
            'status' => 'required', 'current_version' => '2027-02-01', 'accepted_version' => self::VERSION, 'accepted_at' => now()->toIso8601String(),
        ]);
    }

    public function test_no_api_payload_exposes_the_ip_or_user_agent(): void
    {
        $girl = $this->member('girl', false);
        $this->actingAs($girl)->withHeaders(['User-Agent' => 'SecretAgent/9'])->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        foreach ([$this->getJson('/api/v1/auth/me'), $this->getJson('/api/v1/app/auth/me')] as $response) {
            $this->assertStringNotContainsString('198.51.100.77', $response->getContent());
            $this->assertStringNotContainsString('SecretAgent', $response->getContent());
        }
        $this->assertStringNotContainsString('198.51.100.77', UserAgreementAcceptance::query()->sole()->toJson());
    }

    // ---------------------------------------------------------------- the lock

    public function test_a_pending_girl_without_acceptance_still_gets_verification_pending(): void
    {
        $girl = $this->member('girl', false);

        $this->actingAs($girl)->getJson('/api/v1/home')->assertForbidden()
            ->assertExactJson(['message' => 'Your profile is waiting for verification by the LUVZY team.', 'code' => 'verification_pending']);
    }

    public function test_a_verified_girl_without_acceptance_is_locked_but_can_reach_her_account_and_the_accept_route(): void
    {
        $girl = $this->member('girl', true);
        $this->actingAs($girl);

        foreach (['/api/v1/home', '/api/v1/home/explore', '/api/v1/chat/conversations', '/api/v1/calls', '/api/v1/wallet', '/api/v1/host/plans'] as $path) {
            $this->getJson($path)->assertForbidden()->assertExactJson(['message' => self::LOCKED_MESSAGE, 'code' => 'host_terms_required']);
        }
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $this->member('boy', true)->id, 'idempotency_key' => 'call-key-terms-0001'])
            ->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->assertSame(0, CallSession::query()->count());

        // The same allowlist as a pending girl, plus the accept route.
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.host_terms.status', 'required');
        $this->getJson('/api/v1/app/auth/me')->assertOk();
        // Notifications are open to a locked host (see HostTermsReacceptanceTest).
        $this->getJson('/api/v1/notifications')->assertOk();
        $this->getJson('/api/v1/support/requests')->assertOk();
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
    }

    public function test_a_locked_girl_can_sign_out(): void
    {
        $this->actingAs($this->member('girl', true))->postJson('/api/v1/auth/logout')->assertSuccessful();
        $this->actingAs($this->member('girl', true))->postJson('/api/v1/app/auth/logout')->assertSuccessful();
    }

    public function test_a_locked_girl_can_load_member_photos_for_her_notifications_and_safety_screens(): void
    {
        $girl = $this->member('girl', true);
        $this->actingAs($girl);

        $this->assertNotSame('host_terms_required', $this->get('/api/v1/home/profiles/'.$girl->id.'/photo')->json('code'));
        // Other members' avatars show next to her notifications and blocked list; the photo controller keeps its own rules
        // (this boy has no photo file: a plain 404, not the Host Terms lock). See HostTermsReacceptanceTest for a served photo.
        $this->getJson('/api/v1/home/profiles/'.$this->member('boy', true)->id.'/photo')->assertNotFound();
    }

    public function test_accepting_opens_the_member_features(): void
    {
        $girl = $this->member('girl', true);
        $this->actingAs($girl)->getJson('/api/v1/home')->assertForbidden();

        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        $this->getJson('/api/v1/home')->assertOk();
        $this->getJson('/api/v1/wallet')->assertOk();
    }

    public function test_a_boy_is_never_locked(): void
    {
        $this->actingAs($this->member('boy', true))->getJson('/api/v1/home')->assertOk();
        $this->actingAs($this->member('boy', false))->getJson('/api/v1/home')->assertOk();
    }

    public function test_a_version_bump_locks_a_girl_who_accepted_the_old_version(): void
    {
        $girl = $this->member('girl', true, accepted: true);
        $this->actingAs($girl)->getJson('/api/v1/home')->assertOk();

        config(['legal.host_terms.version' => '2027-02-01']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($girl->fresh())->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        // Accepting the old version no longer works; the new one does, and keeps the old record.
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertStatus(409)->assertJsonPath('current_version', '2027-02-01');
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => '2027-02-01', 'accepted' => true])->assertOk()->assertJsonPath('host_terms.status', 'accepted');
        $this->getJson('/api/v1/home')->assertOk();
        $this->assertSame(2, UserAgreementAcceptance::query()->where('user_id', $girl->id)->count());
    }

    public function test_the_shared_girl_channel_is_closed_to_a_locked_girl_but_her_own_channel_is_open(): void
    {
        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
        $locked = $this->member('girl', true);
        $accepted = $this->member('girl', true, accepted: true);
        $auth = ['socket_id' => '1234.5678'];

        $this->actingAs($locked)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.girl'])->assertForbidden();
        $this->actingAs($locked)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Models.User.'.$locked->id])->assertOk();
        $this->actingAs($accepted)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.girl'])->assertOk();
    }

    // ---------------------------------------------------------------- calls

    public function test_a_locked_host_cannot_be_called_and_an_accepted_one_can(): void
    {
        $boy = $this->boy(1000);
        $locked = $this->lockedHost();

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $locked->id, 'idempotency_key' => 'call-key-locked-01'])
            ->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'profile_key' => $this->profileKey($locked), 'idempotency_key' => 'call-key-locked-02'])
            ->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');
        $this->assertSame(0, CallSession::query()->count());

        $this->accept($locked);

        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $locked->id, 'idempotency_key' => 'call-key-locked-03'])->assertSuccessful();
        $this->assertSame(1, CallSession::query()->count());
    }

    public function test_a_random_call_never_picks_a_locked_host(): void
    {
        $boy = $this->boy(1000);
        $locked = $this->lockedHost();

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'idempotency_key' => 'call-key-random-01'])
            ->assertStatus(409)->assertJsonPath('message', 'No hosts are available for a random call right now. Please try again shortly.');
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'profile_key' => $this->profileKey($locked), 'idempotency_key' => 'call-key-random-02'])
            ->assertStatus(409)->assertJsonPath('message', 'This member is no longer available. Shuffle again to find someone else.');
        $this->assertSame(0, CallSession::query()->count());

        $this->accept($locked);
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'idempotency_key' => 'call-key-random-03'])->assertSuccessful()
            ->assertJsonPath('data.call.peer.id', $locked->id);
    }

    // ---------------------------------------------------------------- admin

    public function test_admin_cannot_verify_a_girl_who_has_not_accepted_the_current_terms(): void
    {
        $girl = $this->member('girl', false);
        $this->loginAdmin('super-admin');
        Event::fake([MemberPageUpdated::class]);

        $this->from('/admin/users/'.$girl->id)->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Documents were checked by the team.'])
            ->assertRedirect('/admin/users/'.$girl->id)
            ->assertSessionHasErrors(['is_verified' => 'She must accept the current Host Terms & Conditions (version '.self::VERSION.') before her profile can be verified.']);

        $this->assertFalse((bool) $girl->fresh()->is_verified);
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'users.verification_changed')->count());
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $girl->id)->count());
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_admin_can_verify_once_she_accepted_and_revoking_never_needs_acceptance(): void
    {
        $girl = $this->member('girl', false);
        $this->asMember($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $this->loginAdmin('super-admin');

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Documents were checked by the team.'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue((bool) $girl->fresh()->is_verified);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'users.verification_changed')->count());

        // Revoke: she is pending again, then re-verifying works without accepting the same version a second time.
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Photos did not match the profile.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse((bool) $girl->fresh()->is_verified);
        $this->asMember($girl)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'account_unverified');

        $this->loginAdmin('operations-admin');
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Photos were corrected by the member.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) $girl->fresh()->is_verified);
        $this->assertSame(1, UserAgreementAcceptance::query()->where('user_id', $girl->id)->count());
    }

    public function test_admin_can_revoke_a_verified_girl_who_has_not_accepted(): void
    {
        $girl = $this->member('girl', true);
        $this->loginAdmin('super-admin');

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Verification was withdrawn by the team.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse((bool) $girl->fresh()->is_verified);
    }

    public function test_a_version_bump_also_blocks_verifying_a_girl_who_only_accepted_the_old_version(): void
    {
        $girl = $this->member('girl', false, accepted: true);
        config(['legal.host_terms.version' => '2027-02-01']);
        $this->loginAdmin('super-admin');

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Documents were checked by the team.'])
            ->assertSessionHasErrors('is_verified');
        $this->assertFalse((bool) $girl->fresh()->is_verified);
    }

    public function test_admin_verification_of_a_boy_is_unaffected(): void
    {
        $boy = $this->member('boy', false);
        $this->loginAdmin('super-admin');

        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => true, 'reason' => 'Approving a boy account here.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) $boy->fresh()->is_verified);
    }

    public function test_admin_details_show_host_terms_for_girls_only_and_never_the_ip_or_user_agent(): void
    {
        $girl = $this->member('girl', true);
        $boy = $this->member('boy', true);
        $this->loginAdmin('super-admin');

        $this->get('/admin/users/'.$girl->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('details.account.hostTerms', [
                'status' => 'required', 'currentVersion' => self::VERSION, 'acceptedVersion' => null, 'acceptedAt' => null,
            ]));

        $this->asMember($girl)->withHeaders(['User-Agent' => 'SecretAgent/9'])->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $this->loginAdmin('operations-admin');

        $response = $this->get('/admin/users/'.$girl->id)->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('details.account.hostTerms.status', 'accepted')
            ->where('details.account.hostTerms.currentVersion', self::VERSION)
            ->where('details.account.hostTerms.acceptedVersion', self::VERSION)
            ->where('details.account.hostTerms.acceptedAt', fn (string $at): bool => str_starts_with($at, now()->toDateString())));
        $this->assertStringNotContainsString('198.51.100.77', $response->getContent());
        $this->assertStringNotContainsString('SecretAgent', $response->getContent());

        $this->get('/admin/users/'.$boy->id)->assertOk()->assertInertia(fn ($page) => $page->where('details.account.hostTerms', null));
    }

    // ---------------------------------------------------------------- config

    public function test_config_matches_the_rendered_english_terms_document(): void
    {
        $document = app(LegalDocumentService::class)->render('terms-of-service');

        $this->assertSame(config('legal.host_terms.version'), $document['hostTermsVersion']);
        $this->assertSame(config('legal.host_terms.sha256'), $document['hostTermsSha256']);
        $section = collect($document['sections'])->firstWhere('id', 'host-terms');
        $this->assertSame(
            config('legal.host_terms.sha256'),
            hash('sha256', json_encode($section, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS)),
            'The English host-terms text no longer matches config/legal.php: bump the version and the hash together.',
        );

        // The copy of the original website JSON agrees with the config as well (it is what the hash was first taken from).
        $original = json_decode((string) file_get_contents(base_path('tests/Fixtures/legal/terms-of-service.original.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(config('legal.host_terms.version'), $original['hostTermsVersion']);
        $this->assertSame(config('legal.host_terms.sha256'), $original['hostTermsSha256']);
        $this->assertSame($original['sections'], $document['sections']);
    }

    // ---------------------------------------------------------------- helpers

    /** An online, verified, callable host (the call fixtures accept the terms for every girl) who has NOT accepted them. */
    private function lockedHost(): User
    {
        $host = $this->girl(true);
        DB::table('user_agreement_acceptances')->where('user_id', $host->id)->delete();

        return $host;
    }

    /** Fresh guard state per "request", as in production (the test guards cache the acting user). */
    private function asMember(User $user): static
    {
        $this->app['auth']->forgetGuards();

        Sanctum::actingAs($user->fresh());

        return $this;
    }

    private function accept(User $user): void
    {
        UserFactory::recordHostTermsAcceptance($user, self::VERSION);
    }

    private function member(string $type, bool $verified, bool $accepted = false): User
    {
        $user = $accepted ? User::factory()->acceptedHostTerms()->create() : User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => $verified])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->fresh();
    }

    private function loginAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Terms Admin', 'email' => $roleSlug.'@host-terms.example.test', 'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
