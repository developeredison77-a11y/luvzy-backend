<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\AccountDeletion;
use App\Models\AccountReregistrationBlock;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserReport;
use App\Rules\SafeMemberText;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use LogicException;
use Tests\TestCase;

final class SafetySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_migrations_roll_back_and_apply_again(): void
    {
        $migrations = array_map(static fn (string $file) => require $file, glob(database_path('migrations/2026_12_28_00000[1-6]_*.php')));
        self::assertCount(6, $migrations);

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        self::assertFalse(Schema::hasTable('account_deletions'));
        self::assertFalse(Schema::hasTable('account_reregistration_blocks'));
        self::assertFalse(Schema::hasColumn('chat_messages', 'removed_at'));
        self::assertFalse(Schema::hasColumn('user_reports', 'is_sensitive'));
        self::assertFalse(Schema::hasColumn('story_reports', 'legal_hold'));
        self::assertTrue(Schema::hasColumn('story_reports', 'dedupe_key'));

        foreach ($migrations as $migration) {
            $migration->up();
        }
        self::assertTrue(Schema::hasColumns('user_reports', ['source', 'call_session_id', 'authority_reference', 'legal_hold']));
    }

    public function test_child_safety_permission_goes_to_super_admin_only(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $migration = require database_path('migrations/2026_12_28_000006_add_child_safety_report_permission.php');
        $migration->down();
        self::assertFalse(AdminPermission::query()->where('slug', UserReport::CHILD_SAFETY_PERMISSION)->exists());

        $migration->up();
        $migration->up();

        $roles = AdminRole::query()->whereHas('permissions', fn ($query) => $query->where('slug', UserReport::CHILD_SAFETY_PERMISSION))->pluck('slug');
        self::assertSame(['super-admin'], $roles->all());
    }

    public function test_sensitive_reports_are_visible_only_with_the_permission(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $plain = UserReport::query()->create(['category' => 'spam']);
        $sensitive = UserReport::query()->create(['category' => 'csam', 'is_sensitive' => true, 'authority_reference' => 'REF-1']);

        $moderator = $this->admin('content-moderator');
        $super = $this->admin('super-admin');

        self::assertSame([$plain->id], UserReport::query()->visibleTo(null)->pluck('id')->all());
        self::assertSame([$plain->id], UserReport::query()->visibleTo($moderator)->pluck('id')->all());
        self::assertSame([$plain->id, $sensitive->id], UserReport::query()->visibleTo($super)->orderBy('id')->pluck('id')->all());
        self::assertSame([$sensitive->id], UserReport::query()->sensitive()->pluck('id')->all());
        self::assertSame('REF-1', $sensitive->fresh()->authority_reference);
        self::assertNotSame('REF-1', DB::table('user_reports')->where('id', $sensitive->id)->value('authority_reference'));
    }

    public function test_a_deleted_account_cannot_be_restored_or_given_a_phone(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => User::STATUS_DELETED, 'phone_number' => null])->save();
        self::assertTrue($user->isDeleted());

        // Erasure still edits the tombstone.
        $user->forceFill(['name' => 'Deleted member', 'phone_number' => null])->save();

        foreach ([['status' => 'active'], ['status' => 'suspended'], ['phone_number' => '+910000000000']] as $change) {
            foreach ([User::query()->findOrFail($user->id), User::query()->select('id')->findOrFail($user->id)] as $model) {
                try {
                    $model->forceFill($change)->save();
                    self::fail('The change was saved.');
                } catch (LogicException) {
                }
            }
        }

        self::assertSame('deleted', DB::table('users')->where('id', $user->id)->value('status'));
        self::assertNull(DB::table('users')->where('id', $user->id)->value('phone_number'));
    }

    public function test_deletion_record_and_reregistration_block(): void
    {
        $deletion = AccountDeletion::query()->create([
            'user_id' => User::factory()->create()->id, 'source' => AccountDeletion::SOURCE_APP,
            'completed_steps' => ['tokens'], 'requested_at' => now(), 'retain_until' => now()->addDays(180),
        ]);
        AccountReregistrationBlock::query()->create(['phone_hash' => str_repeat('a', 64), 'account_deletion_id' => $deletion->id, 'reason' => 'violation', 'blocked_until' => now()->addDay()]);
        AccountReregistrationBlock::query()->create(['phone_hash' => str_repeat('b', 64), 'reason' => 'violation', 'blocked_until' => now()->subDay()]);

        self::assertSame(['tokens'], $deletion->fresh()->completed_steps);
        self::assertSame(AccountDeletion::STATUS_PENDING, $deletion->fresh()->status);
        self::assertSame(1, AccountReregistrationBlock::query()->active()->count());
    }

    public function test_safe_member_text_rule_reports_a_translated_message(): void
    {
        $validator = Validator::make(['bio' => 'outcall only'], ['bio' => [new SafeMemberText]]);

        self::assertSame([__('ugc.solicitation')], $validator->errors()->get('bio'));
        self::assertTrue(Validator::make(['bio' => 'Hello there'], ['bio' => [new SafeMemberText]])->passes());
    }

    private function admin(string $role): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => $role, 'email' => $role.'@example.test', 'password' => 'dummy-pass-123', 'is_active' => true]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $role)->value('id'));

        return $admin;
    }
}
