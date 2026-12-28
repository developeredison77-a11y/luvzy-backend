<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountReregistrationBlock;
use App\Support\Auth\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\DeletionFixtures;
use Tests\Feature\Concerns\RegistrationFixtures;
use Tests\TestCase;

/** A confirmed minor who deletes the account cannot come back with the same number before turning 18. */
final class AgeRestrictedReregistrationTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase, RegistrationFixtures;

    private const PHONE = '+919876543215';

    public function test_the_number_is_blocked_until_the_eighteenth_birthday_in_india(): void
    {
        $this->travelTo(Carbon::parse('2026-11-19 06:30:00', 'UTC'));
        $minor = $this->member('boy', ['phone_number' => self::PHONE]);
        $minor->profile->update(['date_of_birth' => '2009-03-10']);
        $this->deleteAccount($minor->fresh());

        $block = AccountReregistrationBlock::query()->sole();
        $this->assertSame(AccountReregistrationBlock::REASON_AGE_RESTRICTED, $block->reason);
        $this->assertSame(PhoneNumber::fingerprint(self::PHONE), $block->phone_hash);
        // Midnight of 10 March 2027 in India.
        $this->assertSame('2027-03-09 18:30:00', $block->blocked_until->utc()->toDateTimeString());

        $this->verifyPhone(self::PHONE)->assertForbidden()->assertJsonPath('code', 'registration_blocked');

        $this->travelTo(Carbon::parse('2027-03-09 18:00:00', 'UTC'));
        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();
        $this->assertTrue(AccountReregistrationBlock::blocksPhone(self::PHONE));

        $this->travelTo(Carbon::parse('2027-03-09 18:31:00', 'UTC'));
        $this->assertFalse(AccountReregistrationBlock::blocksPhone(self::PHONE));
        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();
        $this->assertSame(0, AccountReregistrationBlock::query()->count());
        $this->register(self::PHONE)->assertCreated();
    }

    public function test_an_under_18_date_held_for_admin_review_blocks_until_the_eighteenth_birthday(): void
    {
        $this->travelTo(Carbon::parse('2026-11-19 06:30:00', 'UTC'));
        $member = $this->member('boy', ['phone_number' => self::PHONE]);
        $member->profile->forceFill(['date_of_birth' => '2009-03-10'])->holdBirthDateForReview()->save();
        $this->deleteAccount($member->fresh());

        $block = AccountReregistrationBlock::query()->sole();
        $this->assertSame(AccountReregistrationBlock::REASON_AGE_RESTRICTED, $block->reason);
        $this->assertSame('2027-03-09 18:30:00', $block->blocked_until->utc()->toDateTimeString());
        $this->verifyPhone(self::PHONE)->assertForbidden()->assertJsonPath('code', 'registration_blocked');

        $this->travelTo(Carbon::parse('2027-03-09 18:31:00', 'UTC'));
        $this->register(self::PHONE)->assertCreated();
    }

    public function test_a_held_adult_or_missing_date_leaves_no_block(): void
    {
        foreach (['1990-01-01' => '+919800000013', '' => '+919800000014'] as $birthDate => $phone) {
            $member = $this->member('boy', ['phone_number' => $phone]);
            $member->profile->forceFill(['date_of_birth' => $birthDate === '' ? null : $birthDate])->holdBirthDateForReview()->save();
            $this->deleteAccount($member->fresh());
        }

        $this->assertSame(0, AccountReregistrationBlock::query()->count());
    }

    public function test_an_adult_or_an_unconfirmed_birth_date_leaves_no_block(): void
    {
        $this->deleteAccount($this->member('boy', ['phone_number' => '+919800000011']));

        $unconfirmed = $this->member('boy', ['phone_number' => '+919800000012']);
        DB::table('user_profiles')->where('user_id', $unconfirmed->id)->update(['date_of_birth' => now()->subYears(15)->toDateString(), 'date_of_birth_confirmed_at' => null]);
        $this->deleteAccount($unconfirmed->fresh());

        $this->assertSame(0, AccountReregistrationBlock::query()->count());
    }
}
