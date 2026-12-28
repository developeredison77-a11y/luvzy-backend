<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\HostCallPlan;
use App\Models\User;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ChatEligibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_adults_chat_and_a_member_without_a_birth_date_is_neither_listed_nor_admitted(): void
    {
        $girl = $this->member('girl', 'Meera', '1996-01-01');
        $adult = $this->member('boy', 'Devid John', '1995-01-01');
        $noBirthDate = $this->member('boy', 'No Date', null);
        Sanctum::actingAs($girl);

        $actions = collect($this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->json('data'))->pluck('available_actions', 'name');
        $this->assertContains('chat', $actions['Devid John']);
        $this->assertTrue(collect($this->getJson('/api/v1/home/active-profiles')->assertOk()->json('data'))->pluck('chat_enabled', 'name')['Devid John']);
        $conversation = (int) $this->postJson('/api/v1/chat/conversations', ['participant' => $adult->handle()])->assertOk()->json('data.id');
        // The list shows chats with at least one message.
        ChatMessage::query()->create(['conversation_id' => $conversation, 'sender_id' => $girl->id, 'recipient_id' => $adult->id, 'body' => 'Hi', 'idempotency_key' => 'eligibility-seed-0001']);

        $this->assertNotContains('No Date', $actions->keys());

        Sanctum::actingAs($adult);
        $this->assertContains('Meera', collect($this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->json('data'))->pluck('name'));
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonPath('data.0.participant.name', 'Meera');

        Sanctum::actingAs($noBirthDate);
        $this->getJson('/api/v1/chat/conversations')->assertForbidden()->assertJsonPath('code', 'date_of_birth_required');
    }

    public function test_a_saved_birth_date_under_18_still_blocks_chat_and_listing(): void
    {
        $girl = $this->member('girl', 'Meera', '1996-01-01');
        $minor = $this->member('boy', 'Young Boy', now()->subYears(17)->toDateString());
        Sanctum::actingAs($girl);

        $this->assertNotContains('Young Boy', collect($this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->json('data'))->pluck('name'));
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $minor->id])
            ->assertForbidden()->assertJsonPath('message', 'This member is not available for chat right now.');

        Sanctum::actingAs($minor);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])
            ->assertForbidden()->assertJsonPath('code', 'age_restricted');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    private function member(string $type, string $name, ?string $birthDate): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $plan = $type === 'girl' ? ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')] : [];
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'chat_enabled' => true, ...$plan])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => $birthDate, 'city' => 'Kochi']);

        return $user->refresh();
    }
}
