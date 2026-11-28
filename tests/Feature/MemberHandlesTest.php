<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\User;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class MemberHandlesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_member_gets_a_permanent_random_code_and_a_readable_handle(): void
    {
        $member = $this->member('girl', 'Meera Nair');

        $this->assertMatchesRegularExpression('/\A[a-hj-km-np-z2-9]{8}\z/', $member->public_id);
        $this->assertSame('meera-nair-'.$member->public_id, $member->handle());
        $this->assertNotSame($member->public_id, $this->member('girl', 'Meera Nair')->public_id);

        // Rows written without the model get a code the first time a link is needed.
        $id = DB::table('users')->insertGetId(['name' => 'Bulk Row', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $bulk = User::query()->findOrFail($id);
        $this->assertNull($bulk->public_id);
        $this->assertMatchesRegularExpression('/\Abulk-row-[a-z2-9]{8}\z/', $bulk->handle());
        $this->assertNotNull(DB::table('users')->where('id', $id)->value('public_id'));
    }

    public function test_the_profile_opens_by_handle_by_code_by_old_handle_and_by_numeric_id(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera Nair');
        Sanctum::actingAs($boy);

        $this->getJson('/api/v1/home/profiles/'.$girl->handle())->assertOk()->assertJsonPath('data.id', $girl->id)->assertJsonPath('data.handle', $girl->handle());
        $this->getJson('/api/v1/home/profiles/'.$girl->public_id)->assertOk()->assertJsonPath('data.name', 'Meera Nair');
        // A link made before she renamed still works: only the code counts.
        $this->getJson('/api/v1/home/profiles/old-name-'.$girl->public_id)->assertOk()->assertJsonPath('data.id', $girl->id);
        $this->getJson('/api/v1/home/profiles/'.$girl->id)->assertOk();

        $this->getJson('/api/v1/home/profiles/meera-nair-zzzzzzzz')->assertNotFound();
        $this->getJson('/api/v1/home/profiles/not_valid!')->assertNotFound();
    }

    public function test_lists_return_handles_and_a_chat_opens_by_handle(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $boy = $this->member('boy', 'Arjun');
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $girl = $this->member('girl', 'Meera Nair', ['host_call_plan_id' => $plan->id]);
        Sanctum::actingAs($boy);

        $this->getJson('/api/v1/home/explore')->assertOk()->assertJsonPath('data.0.handle', $girl->handle());
        // Loading a member without the code column never replaces the stored code.
        $partial = User::query()->select(['id', 'name'])->findOrFail($girl->id);
        $this->assertSame($girl->handle(), $partial->handle());
        $this->assertSame($girl->public_id, DB::table('users')->where('id', $girl->id)->value('public_id'));

        $conversation = $this->postJson('/api/v1/chat/conversations', ['participant' => $girl->handle()])->assertOk();
        $conversation->assertJsonPath('data.participant.id', $girl->id)->assertJsonPath('data.participant.handle', $girl->handle());
        // The mobile app still sends numeric ids.
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->assertJsonPath('data.id', $conversation->json('data.id'));
        $this->postJson('/api/v1/chat/conversations', ['participant' => 'someone-zzzzzzzz'])->assertNotFound();
        $this->postJson('/api/v1/chat/conversations', [])->assertUnprocessable();
    }

    /** @param array<string, mixed> $extra */
    private function member(string $type, string $name, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'chat_enabled' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }
}
