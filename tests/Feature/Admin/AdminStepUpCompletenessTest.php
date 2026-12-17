<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Closed-world check: every state-changing admin route needs a recent MFA check unless it is on the explicit
 * allow-list below (non-financial, non-access-control operations). A new admin write route therefore fails this
 * test until someone decides, on purpose, whether it needs step-up.
 */
final class AdminStepUpCompletenessTest extends TestCase
{
    /** Routes that do not need step-up. Pre-auth and MFA flow routes are handled separately. */
    private const NO_STEP_UP = [
        'admin.notification-templates.store', 'admin.notification-templates.update',
        'admin.notification-templates.duplicate', 'admin.notification-templates.toggle', 'admin.notification-templates.destroy',
        'admin.notification-images.store',
        'admin.notification-campaigns.cancel',
        'admin.users.order', 'admin.users.update', 'admin.users.status', 'admin.users.presence',
        'admin.users.verification', 'admin.users.notify-offline', 'admin.users.notifications', 'admin.users.explore-visibility', 'admin.users.host-plan-wait',
        'admin.spotlight.featured-girls.store', 'admin.spotlight.calendar.block', 'admin.spotlight.calendar.unblock',
        'admin.stories.status', 'admin.stories.visibility', 'admin.stories.destroy', 'admin.stories.comments.remove', 'admin.stories.settings.update',
        'admin.profile-image-reviews.update', 'admin.story-reports.status', 'admin.reports.status',
        'admin.contact-requests.reply', 'admin.contact-requests.status',
        'admin.coin-economy.preview', 'admin.broadcasting.auth',
        // Queues a read-only provider sync / marks a provider alert as seen: no money, access or pricing change.
        'admin.accounts-analytics.sync', 'admin.accounts-analytics.alerts.acknowledge',
    ];

    private const PRE_AUTH_OR_MFA_FLOW = [
        'admin.login.store', 'admin.password.email', 'admin.password.update', 'admin.logout',
        'admin.mfa.setup.confirm', 'admin.mfa.challenge.verify', 'admin.mfa.confirm.verify', 'admin.mfa.recovery-codes.acknowledge',
    ];

    /** Money, payout, access-control and pricing operations that must always be behind step-up (owner requirement). */
    private const MUST_STEP_UP = [
        'admin.payments.refund', 'admin.withdrawals.status', 'admin.wallets.adjust', 'admin.coin-packages.update',
        'admin.coin-packages.store', 'admin.coin-economy.settings', 'admin.withdrawals.payout-details', 'admin.users.export',
        'admin.payments.export', 'admin.payments.reconcile', 'admin.administrators.role', 'admin.administrators.mfa-reset',
        // A broadcast and the global automatic-notification switches reach every member.
        'admin.notification-campaigns.store', 'admin.users.notify-online', 'admin.notifications.automatic.settings', 'admin.notifications.automatic.types.update',
        // A per-member override silences or forces one member's notifications.
        'admin.notifications.automatic.users.overrides.update', 'admin.notifications.automatic.users.overrides.reset',
    ];

    public function test_every_state_changing_admin_route_needs_step_up_or_is_explicitly_allow_listed(): void
    {
        $seenAllowListed = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() !== 'admin' && ! str_starts_with($route->uri(), 'admin/')) {
                continue;
            }
            $name = (string) $route->getName();
            $writes = array_diff($route->methods(), ['GET', 'HEAD']) !== [];
            $stepUp = in_array('admin.mfa.recent', $route->gatherMiddleware(), true);

            if (in_array($name, self::PRE_AUTH_OR_MFA_FLOW, true)) {
                $this->assertFalse($stepUp, "$name is part of the login flow");

                continue;
            }
            if (! $writes) {
                continue;
            }
            if (in_array($name, self::NO_STEP_UP, true)) {
                $seenAllowListed[] = $name;
                $this->assertFalse($stepUp, "$name is on the allow-list but has step-up: move it out of the list");

                continue;
            }
            $this->assertTrue($stepUp, "$name ({$route->uri()}) changes state without a recent MFA check and is not on the allow-list");
        }

        $this->assertEqualsCanonicalizing(self::NO_STEP_UP, $seenAllowListed, 'The allow-list names a route that no longer exists');
    }

    public function test_money_payout_and_access_control_routes_always_need_step_up_and_mfa(): void
    {
        foreach (self::MUST_STEP_UP as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('admin.mfa.recent', $middleware, $name);
            $this->assertContains('admin.mfa', $middleware, $name);
        }
    }

    public function test_the_payout_details_read_is_never_a_write_method_bypass(): void
    {
        // A GET that reveals payout details has step-up; no admin GET route may expose export/payout/secret paths without it.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'admin/') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            if (preg_match('/export|payout|secret|download|recovery/', $route->uri()) === 1 && ! str_contains($route->uri(), 'mfa')) {
                $this->assertContains('admin.mfa.recent', $route->gatherMiddleware(), $route->uri());
            }
        }
        $this->addToAssertionCount(1);
    }
}
