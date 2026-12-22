<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserProfile;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class DefaultMemberCityTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalize_city_trims_unicode_whitespace_and_blanks_to_null(): void
    {
        self::assertNull(UserProfile::normalizeCity(null));
        self::assertNull(UserProfile::normalizeCity(''));
        self::assertNull(UserProfile::normalizeCity("  \t\r\n\u{00a0}\u{2000}\u{3000}"));
        self::assertSame('Chennai', UserProfile::normalizeCity("\u{00a0} Chennai\t"));
        self::assertSame('Navi Mumbai', UserProfile::normalizeCity('Navi Mumbai'));
    }

    public function test_backfill_migration_sets_kochi_only_on_blank_boy_and_girl_cities(): void
    {
        $blankBoyNull = $this->profile('boy', null);
        $blankBoySpaces = $this->profile('boy', '   ');
        $blankGirlUnicode = $this->profile('girl', "\u{00a0}\u{2000}\t");
        $blankGirlEmpty = $this->profile('girl', '');
        $keptBoy = $this->profile('boy', 'Pune');
        $keptGirl = $this->profile('girl', ' Chennai ');
        $other = $this->profile('other', null);
        $noType = $this->profile(null, '  ');

        $migration = require database_path('migrations/2026_12_07_000002_default_blank_member_city_to_kochi.php');
        $migration->up();

        foreach ([$blankBoyNull, $blankBoySpaces, $blankGirlUnicode, $blankGirlEmpty] as $profile) {
            $this->assertDatabaseHas('user_profiles', ['id' => $profile->id, 'city' => 'Kochi']);
        }
        $this->assertDatabaseHas('user_profiles', ['id' => $keptBoy->id, 'city' => 'Pune']);
        $this->assertDatabaseHas('user_profiles', ['id' => $keptGirl->id, 'city' => ' Chennai ']);
        $this->assertNull(DB::table('user_profiles')->where('id', $other->id)->value('city'));
        $this->assertSame('  ', DB::table('user_profiles')->where('id', $noType->id)->value('city'));

        $migration->up();
        $migration->down();
        $this->assertSame(4, DB::table('user_profiles')->where('city', 'Kochi')->count());
    }

    public function test_a_new_website_boy_without_a_city_can_be_seen_by_girls(): void
    {
        $this->registerOnWebsite('+919876543210', 'boy', [])->assertCreated();
        $boy = User::query()->where('phone_number', '+919876543210')->firstOrFail();
        self::assertSame('Kochi', $boy->profile->city);

        // A fresh request context: the new boy's session must not stand in for the girl.
        $this->flushSession();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $girl = User::factory()->acceptedHostTermsIf(true)->create(['status' => 'active', 'is_verified' => true]);
        $girl->profile()->create(['account_type' => 'girl', 'city' => 'Pune', 'date_of_birth' => now()->subYears(25)->toDateString()]);

        $this->actingAs($girl)->getJson("/api/v1/home/profiles/{$boy->id}")->assertOk()->assertJsonPath('data.id', $boy->id);
    }

    public function test_admin_cannot_blank_a_members_city(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = AdminUser::query()->create(['name' => 'Admin Test', 'email' => 'ops@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'operations-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        $user = User::factory()->create(['name' => 'Kochi Boy']);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'boy', 'city' => 'Kochi']);
        $form = fn (array $extra): array => [
            'name' => 'Kochi Boy', 'video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true,
            'reason' => 'Support asked for a city change.', ...$extra,
        ];

        foreach ([null, '', '   '] as $blank) {
            $this->patch('/admin/users/'.$user->id, $form(['city' => $blank]))->assertSessionHasErrors(['city']);
            $this->assertSame('Kochi', $user->profile()->firstOrFail()->city);
        }

        $this->patch('/admin/users/'.$user->id, $form(['city' => 'Chennai']))->assertSessionHasNoErrors();
        $this->assertSame('Chennai', $user->profile()->firstOrFail()->city);
    }

    private function profile(?string $accountType, ?string $city): UserProfile
    {
        return User::factory()->create()->profile()->create(['account_type' => $accountType, 'city' => $city]);
    }

    private function registerOnWebsite(string $phone, string $type, array $extra): TestResponse
    {
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $challengeId = $this->postJson('/api/v1/website/auth/otp/request', ['phone' => $phone])->assertAccepted()->json('challenge_id');
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();

        return $this->postJson('/api/v1/website/auth/register', [
            'phone' => $phone,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'City Member',
            'account_type' => $type,
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
            ...$extra,
        ]);
    }
}
