<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\CallSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** A host owns the three communication switches; at least one must stay on, and boys do not have them. */
final class MemberCommunicationSettingsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_a_girl_can_turn_video_calls_off_and_the_response_and_stored_row_match(): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);

        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
        ])->assertOk()
            ->assertJsonPath('communication.video_call_enabled', false)
            ->assertJsonPath('communication.audio_call_enabled', true)
            ->assertJsonPath('communication.chat_enabled', true)
            ->assertJsonPath('message', 'Your call and chat settings were saved.');

        $this->assertDatabaseHas('users', [
            'id' => $girl->id,
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
        ]);
    }

    public function test_all_three_switches_off_are_refused_and_nothing_is_saved(): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);

        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false,
            'audio_call_enabled' => false,
            'chat_enabled' => false,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['communication' => 'Keep at least one of video calls, audio calls or chat turned on.']);

        $girl->refresh();
        $this->assertTrue($girl->video_call_enabled);
        $this->assertTrue($girl->audio_call_enabled);
        $this->assertTrue($girl->chat_enabled);
    }

    public function test_a_boy_cannot_change_communication_settings(): void
    {
        Sanctum::actingAs($this->boy());

        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
        ])->assertForbidden();
    }

    public function test_every_switch_is_required(): void
    {
        Sanctum::actingAs($this->girl());

        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('chat_enabled');
    }

    public function test_communication_settings_require_authentication(): void
    {
        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
        ])->assertUnauthorized();
    }

    public function test_the_me_payload_returns_the_switches_for_a_girl_and_null_for_a_boy(): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);
        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('user.communication.video_call_enabled', true)
            ->assertJsonPath('user.communication.audio_call_enabled', true)
            ->assertJsonPath('user.communication.chat_enabled', true);

        Sanctum::actingAs($this->boy());
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.communication', null);
    }

    public function test_the_mobile_route_updates_the_same_settings(): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);

        $this->patchJson('/api/mobile/v1/home/communication', [
            'video_call_enabled' => true,
            'audio_call_enabled' => false,
            'chat_enabled' => true,
        ])->assertOk()
            ->assertJsonPath('communication.video_call_enabled', true)
            ->assertJsonPath('communication.audio_call_enabled', false)
            ->assertJsonPath('communication.chat_enabled', true);

        $this->assertDatabaseHas('users', ['id' => $girl->id, 'audio_call_enabled' => false]);
    }

    public function test_saving_the_same_values_twice_reports_no_change_and_does_not_broadcast(): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);
        $payload = ['video_call_enabled' => false, 'audio_call_enabled' => true, 'chat_enabled' => true];

        $this->patchJson('/api/v1/home/communication', $payload)->assertOk()->assertJsonPath('changed', true);

        // A real second request loads a fresh model; reusing the acting instance would carry over wasChanged() from the first save.
        Sanctum::actingAs($girl->fresh());
        Event::fake([MemberPageUpdated::class]);
        $this->patchJson('/api/v1/home/communication', $payload)->assertOk()->assertJsonPath('changed', false);

        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->audienceRole === 'boy');
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_a_real_change_reports_changed_and_broadcasts_to_the_boys_audience(): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);
        Event::fake([MemberPageUpdated::class]);

        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false, 'audio_call_enabled' => true, 'chat_enabled' => true,
        ])->assertOk()->assertJsonPath('changed', true);

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0
            && $event->audienceRole === 'boy' && in_array('calls', $event->resources, true));
    }

    public function test_the_twenty_first_request_within_a_minute_is_throttled(): void
    {
        Sanctum::actingAs($this->girl());
        $payload = ['video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true];

        for ($i = 0; $i < 20; $i++) {
            $this->patchJson('/api/v1/home/communication', $payload)->assertOk();
        }
        $this->patchJson('/api/v1/home/communication', $payload)->assertStatus(429);
    }

    public function test_a_video_call_is_refused_after_the_girl_turns_video_calls_off(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        Sanctum::actingAs($girl);
        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
        ])->assertOk();

        Sanctum::actingAs($boy);
        $this->postJson('/api/v1/calls', [
            'type' => 'video',
            'callee_id' => $girl->id,
            'idempotency_key' => 'call-key-000001',
        ])->assertConflict()->assertJsonPath('message', 'This host is not accepting video calls right now.');
        $this->assertSame(0, CallSession::query()->count());

        // The other switches still work: audio calls are accepted.
        $this->postJson('/api/v1/calls', [
            'type' => 'audio',
            'callee_id' => $girl->id,
            'idempotency_key' => 'call-key-000002',
        ])->assertCreated()->assertJsonPath('data.call.peer.id', $girl->id);
    }

    // ---------------------------------------------------------------- stale-write guard (optional `expected`)

    /** @return array<string, array{0: string}> */
    public static function communicationPaths(): array
    {
        return ['website' => ['/api/v1/home/communication'], 'mobile' => ['/api/mobile/v1/home/communication']];
    }

    #[DataProvider('communicationPaths')]
    public function test_a_stale_expected_value_returns_409_with_the_current_settings_and_writes_nothing(string $path): void
    {
        $girl = $this->girl();
        $girl->forceFill(['audio_call_enabled' => false])->save();
        Sanctum::actingAs($girl->fresh());
        Event::fake([MemberPageUpdated::class]);

        $this->patchJson($path, [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'expected' => ['video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'stale_settings')
            ->assertJsonPath('message', 'Your settings were changed elsewhere. We loaded the latest settings.')
            ->assertJsonPath('communication', ['video_call_enabled' => true, 'audio_call_enabled' => false, 'chat_enabled' => true])
            ->assertJsonPath('changed', false);

        $this->assertDatabaseHas('users', ['id' => $girl->id, 'video_call_enabled' => true, 'audio_call_enabled' => false, 'chat_enabled' => true]);
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    #[DataProvider('communicationPaths')]
    public function test_a_matching_expected_value_saves(string $path): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);

        $this->patchJson($path, [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'expected' => ['video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true],
        ])->assertOk()
            ->assertJsonPath('communication.video_call_enabled', false)
            ->assertJsonPath('changed', true);

        $this->assertDatabaseHas('users', ['id' => $girl->id, 'video_call_enabled' => false]);
    }

    public function test_expected_keys_are_each_optional_and_only_given_keys_are_compared(): void
    {
        $girl = $this->girl();
        $girl->forceFill(['chat_enabled' => false])->save();
        Sanctum::actingAs($girl->fresh());

        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => false,
            'expected' => ['video_call_enabled' => true],
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $girl->id, 'video_call_enabled' => false, 'chat_enabled' => false]);
    }

    public function test_a_request_without_expected_behaves_as_before_even_when_values_differ(): void
    {
        $girl = $this->girl();
        $girl->forceFill(['audio_call_enabled' => false])->save();
        Sanctum::actingAs($girl->fresh());

        $this->patchJson('/api/v1/home/communication', [
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
        ])->assertOk()->assertJsonPath('communication.audio_call_enabled', true);
    }

    public function test_expected_values_must_be_booleans(): void
    {
        $girl = $this->girl();
        Sanctum::actingAs($girl);
        $base = ['video_call_enabled' => false, 'audio_call_enabled' => true, 'chat_enabled' => true];

        $this->patchJson('/api/v1/home/communication', $base + ['expected' => ['video_call_enabled' => 'maybe']])
            ->assertUnprocessable()->assertJsonValidationErrors('expected.video_call_enabled');
        $this->patchJson('/api/v1/home/communication', $base + ['expected' => ['chat_enabled' => ['x']]])
            ->assertUnprocessable()->assertJsonValidationErrors('expected.chat_enabled');
        $this->patchJson('/api/mobile/v1/home/communication', $base + ['expected' => 'nope'])
            ->assertUnprocessable()->assertJsonValidationErrors('expected');

        $this->assertDatabaseHas('users', ['id' => $girl->id, 'video_call_enabled' => true]);
    }
}
