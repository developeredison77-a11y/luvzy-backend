<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\AccountReregistrationBlock;
use App\Models\User;
use App\Support\Auth\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\RegistrationFixtures;
use Tests\TestCase;

final class ReregistrationBlockTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    private const PHONE = '+919876543214';

    public function test_a_blocked_number_is_refused_at_verify_until_the_block_expires(): void
    {
        $this->blockNumber();

        $this->verifyPhone(self::PHONE)->assertForbidden()->assertJsonPath('code', 'registration_blocked');

        $this->travel(31)->days();
        $this->register(self::PHONE)->assertCreated();
    }

    public function test_a_block_written_after_verification_still_stops_registration(): void
    {
        $handoff = $this->verifyPhone(self::PHONE)->assertAccepted()->json();
        $this->blockNumber();

        $this->completeRegistration(self::PHONE, $handoff)->assertForbidden()->assertJsonPath('code', 'registration_blocked');
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_number_with_no_block_can_register(): void
    {
        // Deletions without a violation write no block row.
        $this->register(self::PHONE)->assertCreated();
    }

    public function test_an_existing_account_with_the_number_signs_in_as_before(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->forceFill(['phone_number' => self::PHONE, 'phone_verified_at' => now()])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => '1995-01-01', 'city' => 'Mysuru']);
        $this->blockNumber();

        $this->verifyPhone(self::PHONE)->assertOk()->assertJsonPath('user.id', $user->id);
    }

    private function blockNumber(): void
    {
        AccountReregistrationBlock::query()->create([
            'phone_hash' => PhoneNumber::fingerprint(self::PHONE),
            'reason' => AccountReregistrationBlock::REASON_VIOLATION,
            'blocked_until' => now()->addDays(30),
        ]);
    }
}
