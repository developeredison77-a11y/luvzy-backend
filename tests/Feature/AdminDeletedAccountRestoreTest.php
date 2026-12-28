<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Calls\CallPayloadBuilder;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class AdminDeletedAccountRestoreTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    public function test_an_admin_cannot_restore_or_change_a_deleted_account(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $this->seed(HostCallPlanSeeder::class);
        $admin = AdminUser::query()->create(['name' => 'Root', 'email' => 'root@example.test', 'password' => Hash::make('secret-password-123'), 'is_active' => true]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $user = $this->member('boy');
        $this->deleteAccount($user);
        $this->actingAsAdmin($admin);

        foreach (['active', 'suspended'] as $status) {
            $this->patchJson("/admin/users/{$user->id}/status", ['status' => $status, 'reason' => 'Trying to restore it'])
                ->assertUnprocessable()->assertJsonValidationErrors('status');
        }
        $this->patchJson("/admin/users/{$user->id}/verification", ['is_verified' => false, 'reason' => 'Trying to change it'])->assertUnprocessable();
        $this->patchJson("/admin/users/{$user->id}/notifications", ['notifications_enabled' => true, 'reason' => 'Trying to change it'])->assertUnprocessable();
        $this->patchJson("/admin/users/{$user->id}/host-plan-wait", ['reason' => 'Trying to change it'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson("/admin/users/{$user->id}/host-plan", ['plan_id' => HostCallPlan::query()->where('slug', 'premium')->value('id'), 'reason' => 'Trying to change it'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('deleted', $user->fresh()->status);

        $this->get("/admin/users/{$user->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('user.status', 'deleted')
            ->where('can.suspend', false)->where('can.edit', false)->where('can.manageVerification', false)
            ->where('details.account.deletion.status', 'completed')
            ->where('details.account.signInMethod', 'Account deleted'));
        $this->get('/admin/users?status=deleted')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('users.total', 1)->where('analytics.summary.deletedUsers', 1));
    }

    public function test_payloads_never_give_a_deleted_member_a_new_public_code(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $this->deleteAccount($girl);
        $call = new CallSession;
        $call->forceFill(['caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'audio', 'status' => 'ended']);
        $call->id = 1;

        $payload = app(CallPayloadBuilder::class)->make($call, $boy, withGifts: false);

        $this->assertNull($payload['peer']['handle']);
        $this->assertNull($girl->fresh()->handle());
        // A model loaded without the status or code columns.
        $this->assertNull(User::query()->select(['id', 'name'])->findOrFail($girl->id)->handle());
        $this->assertNull(DB::table('users')->where('id', $girl->id)->value('public_id'));
    }
}
