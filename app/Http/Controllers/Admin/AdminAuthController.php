<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminLoginRequest;
use App\Services\Admin\AdminAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class AdminAuthController extends Controller
{
    public function create(): Response|RedirectResponse
    {
        if (Auth::guard('admin')->check()) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/Login');
    }

    public function store(AdminLoginRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $credentials = $request->safe()->only(['email', 'password']);
        $credentials['is_active'] = true;

        if (! Auth::guard('admin')->attempt($credentials, $request->boolean('remember'))) {
            $audit->record($request, 'admin.login', 'failed');

            return back()->withErrors(['email' => 'The provided credentials are invalid.'])->onlyInput('email');
        }

        $request->session()->regenerate();
        $admin = Auth::guard('admin')->user();

        if (! $admin->hasPermission('dashboard.view')) {
            $audit->record($request, 'admin.login', 'denied', $admin);
            Auth::guard('admin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors(['email' => 'This account does not have administration access.']);
        }

        $request->session()->put('admin_password_fingerprint', Auth::guard('admin')->hashPasswordForCookie($admin->getAuthPassword()));
        $audit->record($request, 'admin.login', 'succeeded', $admin);

        return redirect()->intended(route('admin.dashboard', absolute: false));
    }

    public function destroy(Request $request, AdminAuditService $audit): RedirectResponse
    {
        $admin = Auth::guard('admin')->user();
        $audit->record($request, 'admin.logout', 'succeeded', $admin);
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
