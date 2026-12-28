<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountDeletion;
use App\Models\User;
use App\Models\UserStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class LegacyClosureEraseTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    private function legacy(): User
    {
        $user = $this->member('boy', ['status' => 'suspended']);
        UserStatusHistory::query()->create(['user_id' => $user->id, 'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'Member requested account deletion: my words']);

        return $user;
    }

    public function test_dry_run_is_the_default_and_execute_erases_only_old_self_closures(): void
    {
        $legacy = $this->legacy();
        $banned = $this->member();
        $this->suspendByAdmin($banned);
        $active = $this->member();

        $this->artisan('accounts:erase-legacy-closures')->expectsOutput('Dry run: 1 legacy closures found. Run with --execute to erase them.')->assertSuccessful();
        $this->artisan('accounts:erase-legacy-closures', ['--execute' => true, '--dry-run' => true])->assertSuccessful();
        $this->assertSame('suspended', $legacy->fresh()->status);
        $this->assertSame(0, AccountDeletion::query()->count());

        $this->artisan('accounts:erase-legacy-closures', ['--execute' => true])->expectsOutput('Legacy closures: 1 found, 1 deleted, 0 skipped.')->assertSuccessful();

        $this->assertSame('deleted', $legacy->fresh()->status);
        $this->assertNull($legacy->fresh()->email);
        $deletion = AccountDeletion::query()->sole();
        $this->assertSame(AccountDeletion::SOURCE_LEGACY, $deletion->source);
        $this->assertFalse($deletion->violation);
        $this->assertSame(0, UserStatusHistory::query()->where('reason', 'like', '%my words%')->count());
        $this->assertSame('suspended', $banned->fresh()->status);
        $this->assertSame('active', $active->fresh()->status);
    }
}
