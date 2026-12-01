<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminPaymentWebhookIndexRequest;
use App\Models\PaymentWebhookEvent;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\CoinPurchaseReportService;
use App\Services\Admin\RazorpayOpsReportService;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PaymentWebhookController extends Controller
{
    public function index(AdminPaymentWebhookIndexRequest $request, RazorpayOpsReportService $ops): Response
    {
        $filters = $request->filters();

        $events = $ops->query($filters)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25))->withQueryString()
            ->through(fn (PaymentWebhookEvent $event): array => $ops->row($event));

        return Inertia::render('Admin/Payments/Webhooks', [
            'events' => $events,
            'filters' => $filters,
            'eventTypes' => $ops->eventTypes(),
            'monitoring' => $ops->monitoring(),
            'alerts' => $ops->alerts(),
            'pinnedAlerts' => $ops->pinnedAlerts(),
            'alertCounts' => $ops->alertCounts(),
            'alertsMore' => $ops->alertsMore(),
            'pinnedAlertsMore' => $ops->pinnedAlertsMore(),
            'restrictions' => $ops->activeRestrictions(),
            'discrepancies' => $ops->discrepancies(),
            'configuration' => $ops->configuration(),
            'can' => ['replay' => $request->user('admin')->hasPermission('payments.reconcile'), 'review' => $request->user('admin')->hasPermission('payments.reconcile')],
        ]);
    }

    public function replay(Request $request, PaymentWebhookEvent $event, RazorpayWebhookProcessor $processor, AdminAuditService $audit, RazorpayClient $razorpay): RedirectResponse
    {
        $state = CoinPurchaseReportService::webhookState($event);
        if ($state === 'processed') {
            return back()->with('error', 'This webhook event was already applied, so it cannot be replayed.');
        }

        // Without usable keys the event could only fail again and burn an attempt.
        if (! $razorpay->isConfigured()) {
            return back()->with('error', 'Razorpay is not configured. Fix the configuration, then replay this event.');
        }

        $processor->replay($event);
        $audit->record(
            $request,
            'payments.webhook_replay',
            'succeeded',
            $request->user('admin'),
            PaymentWebhookEvent::class,
            $event->getKey(),
            null,
            ['state' => $state, 'attempts' => (int) $event->attempts],
            ['event_type' => $event->event_type, 'queued' => true],
        );

        return back()->with('success', 'Webhook event queued for another attempt.');
    }
}
