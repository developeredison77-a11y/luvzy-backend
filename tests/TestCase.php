<?php

namespace Tests;

use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StorySetting;
use App\Models\UserProfile;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    /** Call tests act as the app (a Sanctum personal access token): starting, accepting and renewing calls refuse website sessions. */
    protected bool $actAsAppClient = false;

    /** See setUp(): a birth date written without a source is treated as confirmed. */
    protected bool $confirmTestBirthDates = true;

    protected function tearDown(): void
    {
        // Symfony keeps trusted hosts in a static. A test that runs requests as production (TrustHosts then sets it) must not
        // make later tests reject their hosts with a 400.
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // No test writes into the real storage folder (registration copies a default profile photo, uploads store files).
        Storage::fake('local');
        // Member routes are for confirmed adults (member.adult), so a test profile that says nothing about its birth date
        // gets an adult one. A test about a missing date passes 'date_of_birth' => null.
        UserProfile::creating(static function (UserProfile $profile): void {
            if (! array_key_exists('date_of_birth', $profile->getAttributes())) {
                $profile->forceFill(['date_of_birth' => '1995-01-01', 'date_of_birth_confirmed_at' => now()]);
            }
        });
        // A birth date a test writes itself (no source stated) counts as confirmed, so fixtures stay short. Application
        // code states its source; a test of the unconfirmed default switches this off.
        UserProfile::saved(function (UserProfile $profile): void {
            if ($this->confirmTestBirthDates && ($profile->wasRecentlyCreated || $profile->wasChanged('date_of_birth'))
                && $profile->date_of_birth !== null && $profile->date_of_birth_confirmed_at === null
                && $profile->date_of_birth_confirmation_source === null) {
                // A query, not a save: the model still holds the previous confirmation as its original value.
                $now = now();
                UserProfile::query()->whereKey($profile->getKey())->update(['date_of_birth_confirmed_at' => $now]);
                $profile->forceFill(['date_of_birth_confirmed_at' => $now])->syncOriginalAttribute('date_of_birth_confirmed_at');
            }
        });
    }

    public function actingAs(UserContract $user, $guard = null)
    {
        if ($this->actAsAppClient && $guard === null) {
            Sanctum::actingAs($user, ['*']);

            return $this;
        }

        return parent::actingAs($user, $guard);
    }

    /** Acts as an admin with the password fingerprint a real login stores in the session. */
    protected function actingAsAdmin(AdminUser $admin): static
    {
        return $this->actingAs($admin, 'admin')->withSession([
            'admin_password_fingerprint' => Auth::guard('admin')->hashPasswordForCookie($admin->getAuthPassword()),
        ]);
    }

    /**
     * Publishes a pending story the way an admin approval does (status, approval time, expiry = approval + lifetime),
     * without the admin request. Every new story starts pending, so tests that need a live story call this after upload.
     */
    protected function approveStory(Story|int $story, ?\DateTimeInterface $at = null): Story
    {
        $story = $story instanceof Story ? $story : Story::query()->findOrFail($story);
        $at = Carbon::instance($at ?? now('UTC'));
        $story->forceFill([
            'status' => 'approved',
            'approved_at' => $at,
            'published_at' => $at,
            'expires_at' => $at->copy()->addDays(StorySetting::current()->expiration_days),
        ])->save();

        return $story->refresh();
    }
}
