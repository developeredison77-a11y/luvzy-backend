<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\HostCallPlan;
use App\Models\SpotlightBooking;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Legal\LegalDocumentService;
use App\Support\MemberPhoto;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Feature coverage for API routes that had no test: documents, notification preferences, read-all, photo status, legacy aliases, spotlight photo. */
final class UntestedApiRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    // ---- GET /api/v1/documents/{document} ----

    /** @return array<string, array{string}> */
    public static function documents(): array
    {
        return array_combine(LegalDocumentService::DOCUMENTS, array_map(static fn (string $d): array => [$d], LegalDocumentService::DOCUMENTS));
    }

    #[DataProvider('documents')]
    public function test_known_documents_are_public_and_return_english_content(string $document): void
    {
        $response = $this->getJson("/api/v1/documents/{$document}")
            ->assertOk()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('meta.document', $document)
            ->assertJsonPath('meta.locale', 'en')
            ->assertJsonStructure(['data', 'meta' => ['document', 'locale', 'host_terms']]);

        $this->assertNotEmpty($response->json('data'));
        if ($document === LegalDocumentService::HOST_TERMS_DOCUMENT) {
            $response->assertJsonPath('meta.host_terms.version', (string) config('legal.host_terms.version'))
                ->assertJsonPath('meta.host_terms.sha256', (string) config('legal.host_terms.sha256'));
        } else {
            $response->assertJsonPath('meta.host_terms', null);
        }
    }

    public function test_unknown_document_is_not_found(): void
    {
        $this->getJson('/api/v1/documents/not-a-document')->assertNotFound();
        $this->getJson('/api/v1/documents/..%2F..%2F.env')->assertNotFound();
        $this->getJson('/api/v1/documents/TERMS-OF-SERVICE')->assertNotFound();
    }

    // ---- PATCH /api/v1/notification-preferences ----

    public function test_notification_preferences_require_authentication(): void
    {
        $this->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => false])->assertUnauthorized();
    }

    public function test_notification_preferences_persist_for_the_caller_only(): void
    {
        $me = $this->member('boy', 'Arjun');
        $other = $this->member('boy', 'Kabir');
        Sanctum::actingAs($me);

        $this->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => false])
            ->assertOk()->assertJsonPath('notifications_enabled', false);
        $this->assertFalse((bool) $me->profile()->first()->notifications_enabled);
        $this->assertTrue((bool) $other->profile()->first()->notifications_enabled);

        $this->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => true])
            ->assertOk()->assertJsonPath('notifications_enabled', true);
        $this->assertTrue((bool) $me->profile()->first()->notifications_enabled);
    }

    public function test_notification_preferences_validate_the_flag(): void
    {
        Sanctum::actingAs($this->member('boy', 'Arjun'));

        $this->patchJson('/api/v1/notification-preferences', [])->assertUnprocessable()->assertJsonValidationErrors('notifications_enabled');
        $this->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('notifications_enabled');
        $this->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => null])->assertUnprocessable()->assertJsonValidationErrors('notifications_enabled');
    }

    // ---- PATCH /api/v1/notifications/read-all ----

    public function test_read_all_requires_authentication(): void
    {
        $this->patchJson('/api/v1/notifications/read-all')->assertUnauthorized();
    }

    public function test_read_all_marks_only_the_callers_notifications_read(): void
    {
        $me = $this->member('boy', 'Arjun');
        $other = $this->member('boy', 'Kabir');
        $mine = [$this->notification($me), $this->notification($me)];
        $theirs = $this->notification($other);
        $alreadyRead = $this->notification($me, now()->subDay());
        $originalReadAt = $alreadyRead->fresh()->read_at;
        Sanctum::actingAs($me);

        $this->patchJson('/api/v1/notifications/read-all')->assertOk()->assertJsonStructure(['message']);

        foreach ($mine as $notification) {
            $this->assertNotNull($notification->fresh()->read_at);
        }
        $this->assertNull($theirs->fresh()->read_at);
        $this->assertEquals($originalReadAt, $alreadyRead->fresh()->read_at);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.unread_count', 0);
    }

    public function test_read_all_tells_the_members_devices_so_the_badge_resets_in_real_time(): void
    {
        $me = $this->member('boy', 'Arjun');
        $this->notification($me);
        Sanctum::actingAs($me);

        foreach (['/api/v1/notifications/read-all', '/api/mobile/v1/notifications/read-all'] as $path) {
            Event::fake([MemberPageUpdated::class]);
            $this->patchJson($path)->assertOk();
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $me->id
                && in_array('notifications', $event->resources, true));
        }
    }

    // ---- GET /api/v1/home/profile/photo/status ----

    public function test_photo_status_requires_authentication(): void
    {
        $this->getJson('/api/v1/home/profile/photo/status')->assertUnauthorized();
    }

    public function test_photo_status_reports_only_the_callers_own_submission(): void
    {
        $me = $this->member('boy', 'Arjun');
        $other = $this->member('boy', 'Kabir');
        $me->forceFill([
            'profile_image_path' => 'user-profile-images/'.$me->id.'/mine.webp',
            'profile_image_moderation_status' => 'rejected',
            'profile_image_moderation_reason' => 'Face not visible',
            'profile_image_submitted_at' => now()->subHour(),
        ])->save();
        $other->forceFill(['profile_image_moderation_status' => 'pending', 'profile_image_moderation_reason' => 'other-secret-reason'])->save();

        $response = $this->actingAs($me)->getJson('/api/v1/home/profile/photo/status')->assertOk()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('reason', 'Face not visible')
            ->assertJsonPath('photo', MemberPhoto::url($me->fresh()));

        $this->assertStringNotContainsString('other-secret-reason', $response->getContent());
        $this->assertStringNotContainsString((string) route('api.website.home.profile-photo', ['user' => $other->id]), $response->getContent());
    }

    public function test_photo_status_has_no_photo_url_before_any_upload(): void
    {
        $me = User::factory()->create(['status' => 'active', 'is_verified' => true]);
        $me->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(24)->toDateString(), 'city' => 'Kochi']);
        $me->forceFill(['profile_image_path' => null])->save();

        $this->actingAs($me)->getJson('/api/v1/home/profile/photo/status')->assertOk()->assertJsonPath('photo', null);
    }

    // ---- legacy active-girls aliases ----

    public function test_active_girls_like_alias_behaves_like_active_profiles_like(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');
        Sanctum::actingAs($boy);
        $key = collect($this->getJson('/api/v1/home/active-profiles')->assertOk()->json('data'))->firstWhere('name', 'Meera')['profile_key'];

        $this->putJson("/api/v1/home/active-girls/{$key}/like", ['active' => true])->assertOk();
        $this->assertDatabaseHas('user_interactions', ['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'like']);

        $this->putJson("/api/v1/home/active-girls/{$key}/like", ['active' => false])->assertOk();
        $this->assertDatabaseMissing('user_interactions', ['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'like']);

        $this->putJson("/api/v1/home/active-girls/{$key}/like", [])->assertUnprocessable()->assertJsonValidationErrors('active');
        $this->putJson('/api/v1/home/active-girls/not-a-key/like', ['active' => true])->assertNotFound();
    }

    public function test_active_girls_like_alias_rejects_a_same_gender_target_like_the_primary_route(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $otherBoy = $this->member('boy', 'Kabir');
        $key = $this->profileKey($otherBoy);
        Sanctum::actingAs($boy);

        $primary = $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true]);
        $alias = $this->putJson("/api/v1/home/active-girls/{$key}/like", ['active' => true]);

        $primary->assertNotFound();
        $alias->assertNotFound();
    }

    public function test_active_girls_alias_routes_require_authentication(): void
    {
        $this->putJson('/api/v1/home/active-girls/abc/like', ['active' => true])->assertUnauthorized();
        $this->getJson('/api/v1/home/active-girls/abc/photo')->assertUnauthorized();
    }

    public function test_active_girls_photo_alias_streams_the_same_photo_as_active_profiles(): void
    {
        Storage::fake('local');
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');
        Storage::disk('local')->put($girl->profile_image_path, 'webp-bytes');
        $key = $this->profileKey($girl);

        $primary = $this->actingAs($boy)->get("/api/v1/home/active-profiles/{$key}/photo")->assertOk();
        $alias = $this->get("/api/v1/home/active-girls/{$key}/photo")->assertOk();

        $this->assertSame($primary->streamedContent(), $alias->streamedContent());
        $this->assertSame('webp-bytes', $alias->streamedContent());
        $this->assertStringContainsString('no-cache', (string) $alias->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $alias->headers->get('X-Content-Type-Options'));
    }

    public function test_active_girls_photo_alias_is_hidden_for_a_same_gender_target_and_a_bad_key(): void
    {
        Storage::fake('local');
        $boy = $this->member('boy', 'Arjun');
        $otherBoy = $this->member('boy', 'Kabir');
        Storage::disk('local')->put($otherBoy->profile_image_path, 'webp-bytes');
        Sanctum::actingAs($boy);

        $this->get('/api/v1/home/active-girls/'.$this->profileKey($otherBoy).'/photo')->assertNotFound();
        $this->get('/api/v1/home/active-girls/garbage/photo')->assertNotFound();
    }

    // ---- GET /api/v1/spotlight/bookings/{booking}/photo ----

    public function test_spotlight_photo_requires_authentication(): void
    {
        $girl = $this->member('girl', 'Meera');
        $booking = $this->booking($girl);

        $this->getJson("/api/v1/spotlight/bookings/{$booking->id}/photo")->assertUnauthorized();
    }

    public function test_spotlight_photo_is_served_to_an_eligible_opposite_gender_viewer(): void
    {
        Storage::fake('local');
        $girl = $this->member('girl', 'Meera');
        Storage::disk('local')->put($girl->profile_image_path, 'spotlight-bytes');
        $booking = $this->booking($girl);
        $boy = $this->member('boy', 'Arjun');

        $response = $this->actingAs($boy)->get("/api/v1/spotlight/bookings/{$booking->id}/photo")->assertOk();

        $this->assertSame('spotlight-bytes', $response->streamedContent());
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
    }

    public function test_spotlight_photo_is_not_served_to_same_category_viewers_including_the_owner(): void
    {
        Storage::fake('local');
        $girl = $this->member('girl', 'Meera');
        Storage::disk('local')->put($girl->profile_image_path, 'spotlight-bytes');
        $booking = $this->booking($girl);
        $otherGirl = $this->member('girl', 'Anika');

        $this->actingAs($otherGirl)->getJson("/api/v1/spotlight/bookings/{$booking->id}/photo")->assertNotFound();
        // Current behavior: the booking owner is the same category as her own booking, so she gets 404 too.
        $this->actingAs($girl)->getJson("/api/v1/spotlight/bookings/{$booking->id}/photo")->assertNotFound();
    }

    public function test_spotlight_photo_is_hidden_across_a_block_and_for_ineligible_bookings(): void
    {
        Storage::fake('local');
        $girl = $this->member('girl', 'Meera');
        Storage::disk('local')->put($girl->profile_image_path, 'spotlight-bytes');
        $booking = $this->booking($girl);
        $boy = $this->member('boy', 'Arjun');
        $url = "/api/v1/spotlight/bookings/{$booking->id}/photo";
        Sanctum::actingAs($boy);

        $this->get($url)->assertOk();

        DB::table('user_interactions')->insert(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson($url)->assertNotFound();
        DB::table('user_interactions')->where('type', 'block')->delete();
        $this->get($url)->assertOk();

        $booking->forceFill(['status' => 'cancelled'])->save();
        $this->getJson($url)->assertNotFound();
        $booking->forceFill(['status' => 'confirmed'])->save();

        $girl->forceFill(['is_verified' => false])->save();
        $this->getJson($url)->assertNotFound();
    }

    public function test_spotlight_photo_is_hidden_when_the_booking_is_not_for_today_or_missing(): void
    {
        Storage::fake('local');
        $girl = $this->member('girl', 'Meera');
        Storage::disk('local')->put($girl->profile_image_path, 'spotlight-bytes');
        $future = $this->booking($girl, now('UTC')->addDays(3)->toDateString());
        Sanctum::actingAs($this->member('boy', 'Arjun'));

        $this->getJson("/api/v1/spotlight/bookings/{$future->id}/photo")->assertNotFound();
        $this->getJson('/api/v1/spotlight/bookings/999999/photo')->assertNotFound();
        $this->getJson('/api/v1/spotlight/bookings/abc/photo')->assertNotFound();
    }

    // ---- helpers ----

    private function member(string $type, string $name): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $plan = $type === 'girl' ? ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')] : [];
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'last_seen_at' => now(), 'chat_enabled' => true, 'profile_image_path' => 'users/'.$name.'.webp', ...$plan])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(24)->toDateString(), 'city' => 'Kochi', 'notifications_enabled' => true]);

        return $user->refresh();
    }

    private function notification(User $user, mixed $readAt = null): UserNotification
    {
        return UserNotification::query()->create([
            'user_id' => $user->id,
            'title' => 'Hello',
            'message' => 'A notification',
            'type' => 'system.test',
            'read_at' => $readAt,
        ]);
    }

    private function profileKey(User $person): string
    {
        return strtr(rtrim(Crypt::encryptString((string) $person->id), '='), '+/', '-_');
    }

    private function booking(User $user, ?string $date = null): SpotlightBooking
    {
        $booking = SpotlightBooking::query()->create([
            'reference' => 'SPL'.strtoupper(bin2hex(random_bytes(5))),
            'user_id' => $user->id,
            'user_name_snapshot' => $user->name,
            'gender_category' => $user->profile->account_type,
            'idempotency_key' => bin2hex(random_bytes(8)),
            'package_code' => 'custom',
            'day_count' => 1,
            'coins_charged' => 150,
            'pricing_snapshot' => [],
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'debit_ledger_key' => 'debit-'.bin2hex(random_bytes(8)),
        ]);
        $booking->dates()->create(['spotlight_date' => $date ?? now('UTC')->toDateString()]);

        return $booking;
    }
}
