<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class AdminPasswordResetController extends Controller
{
    public function requestLink(): Response
    {
        return Inertia::render('Admin/ForgotPassword');
    }

    public function sendLink(Request $request): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        Password::broker('admin_users')->sendResetLink($validated);

        return back()->with('success', 'If the administrator account exists, a password reset link will be sent.');
    }

    public function edit(Request $request, string $token): Response
    {
        return Inertia::render('Admin/ResetPassword', ['token' => $token, 'email' => $request->query('email', '')]);
    }

    public function reset(Request $request): RedirectResponse
    {
        $validated = Validator::make($request->all(), [
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:14', 'confirmed'],
        ])->validate();

        $status = Password::broker('admin_users')->reset(
            $validated,
            static function ($admin, string $password): void {
                $admin->forceFill(['password' => Hash::make($password)])->setRememberToken(Str::random(60));
                $admin->save();
                event(new PasswordReset($admin));
            },
        );

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('admin.login')->with('success', 'Password updated. Sign in with your new password.')
            // One message for every failure, so a bad token cannot tell whether the email belongs to an administrator.
            : back()->withErrors(['email' => __('passwords.token')]);
    }
}
