<?php

namespace Tests;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // No test writes into the real storage folder (registration copies a default profile photo, uploads store files).
        Storage::fake('local');
    }

    /** Acts as an admin with the password fingerprint a real login stores in the session. */
    protected function actingAsAdmin(AdminUser $admin): static
    {
        return $this->actingAs($admin, 'admin')->withSession([
            'admin_password_fingerprint' => Auth::guard('admin')->hashPasswordForCookie($admin->getAuthPassword()),
        ]);
    }
}
