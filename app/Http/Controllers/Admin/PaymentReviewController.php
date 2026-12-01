<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PaymentReviewReasonRequest;
use App\Http\Requests\Admin\ResolvePaymentReviewRequest;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\PaymentDiscrepancy;
use App\Models\PaymentRestriction;
use App\Services\Admin\AdminAuditService;
use App\Services\Payments\PaymentRepairService;
use App\Services\Payments\PaymentRestrictionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Admin review of payment alerts, temporary order restrictions and audit discrepancies. Every action needs
 * `payments.reconcile` and a recent MFA check (route middleware) and is written to the admin audit log.
 */
final class PaymentReviewController extends Controller
{
    public function acknowledgeAlert(Request $request, PaymentAlert $alert, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        $changed = PaymentAlert::query()->whereKey($alert->getKey())->where('status', PaymentAlert::OPEN)
            ->update(['status' => PaymentAlert::ACKNOWLEDGED, 'acknowledged_by_admin_id' => $admin->getKey(), 'acknowledged_at' => now()]);
        if ($changed === 0) {
            return back()->with('error', 'This alert is no longer open.');
        }

        $audit->record($request, 'payments.alert_acknowledge', 'succeeded', $admin, PaymentAlert::class, $alert->getKey(), null, ['status' => $alert->status], ['status' => PaymentAlert::ACKNOWLEDGED, 'rule' => $alert->rule, 'user_id' => $alert->user_id]);

        return back()->with('success', 'Alert acknowledged.');
    }

    public function resolveAlert(ResolvePaymentReviewRequest $request, PaymentAlert $alert, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        $note = $request->string('note')->trim()->toString();
        $changed = PaymentAlert::query()->whereKey($alert->getKey())->whereIn('status', [PaymentAlert::OPEN, PaymentAlert::ACKNOWLEDGED])
            ->update(['status' => PaymentAlert::RESOLVED, 'resolved_by_admin_id' => $admin->getKey(), 'resolved_at' => now(), 'resolution_note' => $note]);
        if ($changed === 0) {
            return back()->with('error', 'This alert was already resolved.');
        }

        $audit->record($request, 'payments.alert_resolve', 'succeeded', $admin, PaymentAlert::class, $alert->getKey(), $note, ['status' => $alert->status], ['status' => PaymentAlert::RESOLVED, 'rule' => $alert->rule, 'user_id' => $alert->user_id]);

        return back()->with('success', 'Alert resolved.');
    }

    public function liftRestriction(PaymentReviewReasonRequest $request, PaymentRestriction $restriction, PaymentRestrictionService $restrictions, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        $reason = $request->string('reason')->trim()->toString();
        if (! $restrictions->lift($restriction, $admin, $reason)) {
            return back()->with('error', 'This restriction has already ended or was lifted.');
        }

        $audit->record(
            $request,
            'payments.restriction_lift',
            'succeeded',
            $admin,
            PaymentRestriction::class,
            $restriction->getKey(),
            $reason,
            ['user_id' => $restriction->user_id, 'rule' => $restriction->rule, 'ends_at' => $restriction->ends_at?->toIso8601String(), 'active' => true],
            ['active' => false],
        );

        return back()->with('success', 'Restriction lifted. The member can create coin orders again.');
    }

    public function acknowledgeDiscrepancy(Request $request, PaymentDiscrepancy $discrepancy, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        $changed = PaymentDiscrepancy::query()->whereKey($discrepancy->getKey())->where('status', PaymentDiscrepancy::OPEN)->update(['status' => PaymentDiscrepancy::ACKNOWLEDGED]);
        if ($changed === 0) {
            return back()->with('error', 'This finding is no longer open.');
        }

        $audit->record($request, 'payments.discrepancy_acknowledge', 'succeeded', $admin, PaymentDiscrepancy::class, $discrepancy->getKey(), null, ['status' => $discrepancy->status], ['status' => PaymentDiscrepancy::ACKNOWLEDGED, 'type' => $discrepancy->type]);

        return back()->with('success', 'Finding acknowledged.');
    }

    public function resolveDiscrepancy(ResolvePaymentReviewRequest $request, PaymentDiscrepancy $discrepancy, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        $note = $request->string('note')->trim()->toString();
        $changed = PaymentDiscrepancy::query()->whereKey($discrepancy->getKey())->whereIn('status', [PaymentDiscrepancy::OPEN, PaymentDiscrepancy::ACKNOWLEDGED])
            ->update(['status' => PaymentDiscrepancy::RESOLVED, 'resolution' => $note, 'resolved_by_admin_id' => $admin->getKey(), 'resolved_at' => now()]);
        if ($changed === 0) {
            return back()->with('error', 'This finding was already resolved.');
        }

        $audit->record($request, 'payments.discrepancy_resolve', 'succeeded', $admin, PaymentDiscrepancy::class, $discrepancy->getKey(), $note, ['status' => $discrepancy->status], ['status' => PaymentDiscrepancy::RESOLVED, 'type' => $discrepancy->type]);

        return back()->with('success', 'Finding resolved. It reopens if the next audit still finds it.');
    }

    public function repairDiscrepancy(PaymentReviewReasonRequest $request, PaymentDiscrepancy $discrepancy, PaymentRepairService $repair, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        $reason = $request->string('reason')->trim()->toString();
        if ($discrepancy->status === PaymentDiscrepancy::RESOLVED) {
            return back()->with('error', 'This finding was already resolved.');
        }
        if (! PaymentRepairService::canRepair($discrepancy)) {
            return back()->with('error', 'No in-app action repairs this kind of finding. A wallet adjustment moves the balance and the ledger together, so it cannot fix a wallet projection mismatch. Investigate, then resolve the finding with a note.');
        }

        $purchase = CoinPurchase::query()->find($discrepancy->coin_purchase_id);
        if ($purchase === null) {
            return back()->with('error', 'The purchase no longer exists, so there is nothing to repair. Resolve the finding with a note.');
        }

        $before = $repair->snapshot($purchase);
        try {
            $outcome = $repair->repairPurchase($purchase);
        } catch (Throwable $exception) {
            // The repair runs inside its own transactions, so nothing was half-written. Keep the failed attempt on record.
            report($exception);
            $audit->record($request, 'payments.discrepancy_repair', 'failed', $admin, PaymentDiscrepancy::class, $discrepancy->getKey(), $reason, $before + ['type' => $discrepancy->type], $repair->snapshot($purchase) + ['outcome' => 'exception', 'error' => $exception::class]);

            return back()->with('error', 'The repair failed unexpectedly and credited nothing. Check the purchase, then try again or resolve the finding with a note.');
        }
        $after = $repair->snapshot($purchase) + ['outcome' => $outcome];
        $done = in_array($outcome, PaymentRepairService::SUCCESS_OUTCOMES, true);

        $audit->record($request, 'payments.discrepancy_repair', $done ? 'succeeded' : 'failed', $admin, PaymentDiscrepancy::class, $discrepancy->getKey(), $reason, $before + ['type' => $discrepancy->type], $after);

        if (! $done) {
            return back()->with('error', 'Nothing was credited (outcome: '.$outcome.'). Check the purchase and Razorpay, then resolve the finding with a note if needed.');
        }

        PaymentDiscrepancy::query()->whereKey($discrepancy->getKey())->whereIn('status', [PaymentDiscrepancy::OPEN, PaymentDiscrepancy::ACKNOWLEDGED])
            ->update(['status' => PaymentDiscrepancy::RESOLVED, 'resolution' => mb_substr(PaymentDiscrepancy::REPAIRED.' ('.$outcome.'): '.$reason, 0, 1000), 'resolved_by_admin_id' => $admin->getKey(), 'resolved_at' => now()]);

        return back()->with('success', $outcome === 'already_consistent' ? 'The ledger already had the credit; nothing was added.' : 'Repair done through the normal settlement path (credited at most once).');
    }
}
