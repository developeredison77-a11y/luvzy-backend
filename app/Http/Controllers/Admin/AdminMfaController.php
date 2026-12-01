<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\AdminMfaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Mandatory two-factor authentication for administrators: enrolment, sign-in challenge, step-up confirmation,
 * recovery codes and the super-admin reset of another administrator.
 */
final class AdminMfaController extends Controller
{
    private const LOCKED_MESSAGE = 'Too many attempts. Try again later.';

    private const INVALID_MESSAGE = 'The code could not be verified.';

    public function __construct(private readonly AdminMfaService $mfa, private readonly AdminAuditService $audit) {}

    public function setup(Request $request): Response|RedirectResponse
    {
        $admin = $this->admin();
        if ($admin->hasConfirmedTwoFactor()) {
            return redirect()->route('admin.dashboard');
        }
        // The secret belongs to this session alone (see AdminMfaService::pendingSecret()); every view of it is audited.
        $isNew = $this->mfa->peekPendingSecret($request->session(), $admin) === null;
        $secret = $this->mfa->pendingSecret($request->session(), $admin);
        if ($isNew) {
            $this->audit->record($request, 'admin.mfa.enrolment_started', 'succeeded', $admin);
        }
        $this->audit->record($request, 'admin.mfa.setup_viewed', 'succeeded', $admin);

        return Inertia::render('Admin/Mfa/Setup', [
            'qrCode' => $this->mfa->qrCodeDataUri($admin, $secret),
            // The manual key is the secret itself: it is sent only on this page, to the signed-in admin still enrolling.
            'manualKey' => trim(chunk_split($secret, 4, ' ')),
            'email' => $admin->email,
        ]);
    }

    public function confirmSetup(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        if ($admin->hasConfirmedTwoFactor()) {
            return redirect()->route('admin.dashboard');
        }
        $code = $this->validatedCode($request);
        $this->guardAttempts($request, $admin, 'admin.mfa.enrolment_confirm');

        $secret = $this->mfa->peekPendingSecret($request->session(), $admin);
        $step = $secret === null ? null : $this->mfa->verifyEnrolmentCode($secret, $code);
        $codes = $step === null ? null : $this->mfa->confirmEnrolment($admin, $secret, $step);
        if ($codes === null) {
            return $this->failed($request, $admin, 'admin.mfa.enrolment_confirm');
        }

        $this->mfa->forgetPendingSecret($request->session());
        $this->mfa->clearAttempts($request, $admin);
        $this->mfa->markVerified($request, $admin);
        Inertia::clearHistory();
        $this->mfa->stashPendingCodes($request->session(), $codes);
        $this->audit->record($request, 'admin.mfa.enrolment_confirm', 'succeeded', $admin);

        return redirect()->route('admin.mfa.recovery-codes');
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        $admin = $this->admin();
        if (! $admin->hasConfirmedTwoFactor()) {
            return redirect()->route('admin.mfa.setup');
        }
        if ($this->mfa->sessionVerified($request, $admin)) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/Mfa/Challenge', ['email' => $admin->email]);
    }

    public function verifyChallenge(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        if (! $admin->hasConfirmedTwoFactor()) {
            return redirect()->route('admin.mfa.setup');
        }
        $usesRecovery = $request->filled('recovery_code');
        $request->validate($usesRecovery
            ? ['recovery_code' => ['required', 'string', 'max:40']]
            : ['code' => ['required', 'string', 'max:20']]);
        $this->guardAttempts($request, $admin, 'admin.mfa.challenge');

        $ok = $usesRecovery
            ? $this->mfa->consumeRecoveryCode($admin, (string) $request->input('recovery_code'))
            : $this->mfa->verifyTotp($admin, (string) $request->input('code'));
        if (! $ok) {
            return $this->failed($request, $admin, 'admin.mfa.challenge', $usesRecovery ? 'recovery_code' : 'code');
        }

        $this->mfa->clearAttempts($request, $admin);
        $this->mfa->markVerified($request, $admin);
        Inertia::clearHistory();
        $this->audit->record(
            $request,
            $usesRecovery ? 'admin.mfa.recovery_code_used' : 'admin.mfa.challenge',
            'succeeded',
            $admin,
            after: $usesRecovery ? ['recovery_codes_remaining' => $this->mfa->recoveryCodesRemaining($admin)] : null,
        );

        return redirect(AdminMfaService::pullIntended($request));
    }

    public function confirm(Request $request): Response
    {
        return Inertia::render('Admin/Mfa/Confirm', ['intended' => AdminMfaService::safeIntended($request->query('intended'))]);
    }

    public function verifyConfirm(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        $usesRecovery = $request->filled('recovery_code');
        $request->validate($usesRecovery
            ? ['recovery_code' => ['required', 'string', 'max:40']]
            : ['code' => ['required', 'string', 'max:20']]);
        $intended = AdminMfaService::safeIntended($request->input('intended'));
        $this->guardAttempts($request, $admin, 'admin.mfa.step_up');

        $ok = $usesRecovery
            ? $this->mfa->consumeRecoveryCode($admin, (string) $request->input('recovery_code'))
            : $this->mfa->verifyTotp($admin, (string) $request->input('code'));
        if (! $ok) {
            return $this->failed($request, $admin, 'admin.mfa.step_up', $usesRecovery ? 'recovery_code' : 'code');
        }

        $this->mfa->clearAttempts($request, $admin);
        $this->mfa->markVerified($request, $admin);
        Inertia::clearHistory();
        $this->audit->record(
            $request,
            $usesRecovery ? 'admin.mfa.recovery_code_used' : 'admin.mfa.step_up',
            'succeeded',
            $admin,
            after: $usesRecovery ? ['recovery_codes_remaining' => $this->mfa->recoveryCodesRemaining($admin), 'via' => 'step_up'] : null,
        );

        return redirect($intended);
    }

    public function recoveryCodes(Request $request): Response|RedirectResponse
    {
        $codes = $this->mfa->pendingCodes($request->session());
        if ($codes === null) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/Mfa/RecoveryCodes', ['codes' => $codes]);
    }

    public function acknowledgeRecoveryCodes(Request $request): RedirectResponse
    {
        $request->validate(['acknowledged' => ['accepted']]);
        $request->session()->forget(AdminMfaService::SESSION_PENDING_CODES);
        Inertia::clearHistory();

        return redirect(AdminMfaService::pullIntended($request))->with('success', 'Recovery codes saved. They will not be shown again.');
    }

    public function security(): Response
    {
        $admin = $this->admin();

        return Inertia::render('Admin/Security', [
            'mfa' => [
                'enrolled' => $admin->hasConfirmedTwoFactor(),
                'confirmedAt' => $admin->two_factor_confirmed_at?->toISOString(),
                'recoveryCodesRemaining' => $this->mfa->recoveryCodesRemaining($admin),
                'enforced' => AdminMfaService::enforced(),
            ],
        ]);
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        abort_unless($admin->hasConfirmedTwoFactor(), 409);
        $codes = $this->mfa->regenerateRecoveryCodes($admin);
        $this->mfa->stashPendingCodes($request->session(), $codes);
        $this->audit->record($request, 'admin.mfa.recovery_codes_regenerated', 'succeeded', $admin);

        return redirect()->route('admin.mfa.recovery-codes');
    }

    /** Super-admin reset of another administrator: they enrol again at the next sign in and every session of theirs ends. */
    public function reset(Request $request, AdminUser $admin): RedirectResponse
    {
        $actor = $this->admin();
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        if ($actor->is($admin)) {
            $this->audit->record($request, 'admin.mfa.reset', 'denied', $actor, AdminUser::class, $admin->getKey(), $data['reason']);
            throw ValidationException::withMessages(['reason' => 'You cannot reset your own two-factor authentication.']);
        }

        // Same hierarchy as role assignment: only a super admin may touch a super admin's access.
        if ($admin->roles()->where('slug', 'super-admin')->exists() && ! $actor->roles()->where('slug', 'super-admin')->exists()) {
            $this->audit->record($request, 'admin.mfa.reset', 'denied', $actor, AdminUser::class, $admin->getKey(), $data['reason']);
            abort(403);
        }

        $wasEnrolled = $admin->hasConfirmedTwoFactor();
        $this->mfa->reset($admin);
        $this->audit->record($request, 'admin.mfa.reset', 'succeeded', $actor, AdminUser::class, $admin->getKey(), trim($data['reason']), ['enrolled' => $wasEnrolled], ['enrolled' => false]);

        return back()->with('success', 'Two-factor authentication reset. The administrator must enrol again at the next sign in.');
    }

    private function admin(): AdminUser
    {
        /** @var AdminUser */
        return Auth::guard('admin')->user();
    }

    private function validatedCode(Request $request): string
    {
        return (string) $request->validate(['code' => ['required', 'string', 'max:20']])['code'];
    }

    private function guardAttempts(Request $request, AdminUser $admin, string $action): void
    {
        if (! $this->mfa->beginAttempt($request, $admin, $action)) {
            throw ValidationException::withMessages([$request->filled('recovery_code') ? 'recovery_code' : 'code' => self::LOCKED_MESSAGE]);
        }
    }

    private function failed(Request $request, AdminUser $admin, string $action, string $field = 'code'): RedirectResponse
    {
        $this->audit->record($request, $action, 'failed', $admin);

        return back()->withErrors([$field => self::INVALID_MESSAGE]);
    }
}
