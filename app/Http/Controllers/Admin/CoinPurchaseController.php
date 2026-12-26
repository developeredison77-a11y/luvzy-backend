<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminPaymentIndexRequest;
use App\Http\Requests\Admin\ExportPaymentsRequest;
use App\Http\Requests\Admin\RefundCoinPurchaseRequest;
use App\Models\CoinPurchase;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\CoinPurchaseReportService;
use App\Services\Payments\CoinPurchaseRefundService;
use App\Services\Payments\PaymentsNotConfigured;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayGatewayException;
use App\Services\Payments\RazorpayReconciliationService;
use App\Services\Payments\RazorpayRefundOutcomeUnknown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CoinPurchaseController extends Controller
{
    /** Largest CSV export, in rows. Bigger selections are refused so exports stay reviewable. */
    public const EXPORT_ROW_CAP = 5000;

    private const RECONCILE_OUTCOMES = [
        'credited' => ['success', 'Razorpay confirmed the payment. Coins were credited.'],
        'duplicate_payment' => ['success', 'The order was already paid; the extra payment is flagged for review.'],
        'expired' => ['success', 'No payment arrived before the order expired. The purchase is now closed as expired.'],
        'expired_not_captured' => ['success', 'The payment was authorized after the order expired, so it was not captured. Razorpay releases it automatically.'],
        'pending' => ['success', 'Razorpay shows no completed payment yet. The purchase was left unchanged.'],
        'processing' => ['success', 'The payment is still being processed by Razorpay.'],
        'failed' => ['error', 'Razorpay reports the payment as failed.'],
        'mismatch' => ['error', 'The Razorpay payment does not match this purchase, so nothing was credited.'],
    ];

    public function index(AdminPaymentIndexRequest $request, CoinPurchaseReportService $report): Response
    {
        $filters = $request->filters();
        $admin = $request->user('admin');
        $sorts = ['created_at' => 'created_at', 'paid_at' => 'paid_at', 'amount_minor' => 'amount_minor', 'status' => 'status'];

        $purchases = $report->query($admin, $filters)
            ->orderBy($sorts[$filters['sort'] ?? 'created_at'], $filters['direction'] ?? 'desc')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString()
            ->through(fn (CoinPurchase $purchase): array => $report->row($purchase));

        return Inertia::render('Admin/Payments/Index', [
            'purchases' => $purchases,
            'filters' => $filters,
            'summary' => $report->summary($filters),
            'can' => [
                'refund' => $admin->hasPermission('payments.refund'),
                'export' => $admin->hasPermission('exports.create'),
                'reconcile' => $admin->hasPermission('payments.reconcile'),
            ],
        ]);
    }

    public function export(ExportPaymentsRequest $request, CoinPurchaseReportService $report, AdminAuditService $audit): StreamedResponse
    {
        $query = $report->query($request->user('admin'), $request->filters());

        // Count through a light id-only query first, so an oversized selection is refused before any row is loaded.
        abort_if((clone $query)->toBase()->limit(self::EXPORT_ROW_CAP + 1)->pluck('coin_purchases.id')->count() > self::EXPORT_ROW_CAP, 413, 'Narrow the filters to export at most '.number_format(self::EXPORT_ROW_CAP).' payment rows.');

        $purchases = $query->orderByDesc('id')->limit(self::EXPORT_ROW_CAP)->get();

        $audit->record(
            $request,
            'payments.export',
            'succeeded',
            $request->user('admin'),
            CoinPurchase::class,
            null,
            $request->string('reason')->trim()->toString(),
            null,
            ['row_count' => $purchases->count(), 'filters' => $request->filters()],
        );

        return response()->streamDownload(static function () use ($purchases): void {
            $output = fopen('php://output', 'w');
            $write = static function (array $cells) use ($output): void {
                fputcsv($output, array_map(static fn (mixed $cell): string => self::csvSafe($cell), $cells), ',', '"', '\\', "\r\n");
            };
            $write(['id', 'created_at', 'paid_at', 'status', 'mode', 'platform', 'user_id', 'package_name', 'total_coins', 'amount_minor', 'currency', 'refunded_minor', 'provider_order_id', 'provider_payment_id', 'dispute_status']);
            foreach ($purchases as $purchase) {
                $write([
                    $purchase->id, $purchase->created_at?->toISOString(), $purchase->paid_at?->toISOString(), $purchase->status, $purchase->mode, $purchase->platform,
                    $purchase->user_id, $purchase->package_name, $purchase->total_coins, $purchase->amount_minor, $purchase->currency, $purchase->refunded_minor,
                    $purchase->provider_order_id, $purchase->provider_payment_id, $purchase->dispute_status,
                ]);
            }
            fclose($output);
        }, 'luvzy-payments-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Play purchases are refunded in Play Console and arrive via the voided-purchases poll, never through Razorpay. */
    private static function refuseGooglePlay(CoinPurchase $purchase): void
    {
        abort_if($purchase->provider === CoinPurchase::PROVIDER_GOOGLE_PLAY, 422, 'Google Play purchases are refunded in Play Console.');
    }

    /** Neutralise spreadsheet formulas: a cell starting with = + - @ tab or CR gets a leading single quote. */
    private static function csvSafe(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    public function reconcile(Request $request, CoinPurchase $purchase, RazorpayClient $razorpay, RazorpayReconciliationService $reconciliation, AdminAuditService $audit): RedirectResponse
    {
        self::refuseGooglePlay($purchase);
        if (! $razorpay->isConfigured()) {
            return back()->with('error', 'Razorpay is not configured, so this purchase cannot be reconciled.');
        }
        if ($purchase->provider !== 'razorpay' || ($purchase->mode !== null && $purchase->mode !== $razorpay->mode())) {
            return back()->with('error', 'This purchase was made in '.($purchase->mode ?? 'another').' mode, but Razorpay is currently in '.$razorpay->mode().' mode. Switch modes to reconcile it.');
        }

        $admin = $request->user('admin');
        $before = ['status' => $purchase->status];
        try {
            $outcome = $reconciliation->reconcilePurchase($purchase);
        } catch (PaymentsNotConfigured) {
            return back()->with('error', 'Razorpay is not configured, so this purchase cannot be reconciled.');
        } catch (RazorpayGatewayException $exception) {
            $audit->record($request, 'payments.reconcile', 'failed', $admin, CoinPurchase::class, $purchase->getKey(), null, $before, ['error' => 'gateway_error']);

            return back()->with('error', 'Razorpay could not be reached: '.$exception->getMessage());
        }

        // Also settle this purchase's refund requests that no webhook has confirmed (never fails the whole action).
        $refundResults = $reconciliation->reconcileOpenRefunds($purchase);
        // And refunds made outside this admin (Razorpay Dashboard) whose webhook was lost; only a credited purchase has coins to claw back.
        foreach ($reconciliation->sweepRefunds($purchase->fresh() ?? $purchase) as $result => $count) {
            $refundResults[$result] = ($refundResults[$result] ?? 0) + $count;
        }

        $purchase->refresh();
        $audit->record($request, 'payments.reconcile', 'succeeded', $admin, CoinPurchase::class, $purchase->getKey(), null, $before, ['status' => $purchase->status, 'outcome' => $outcome] + ($refundResults === [] ? [] : ['refunds' => $refundResults]));
        [$flash, $message] = self::RECONCILE_OUTCOMES[$outcome] ?? ['success', 'Reconciliation finished with outcome '.$outcome.'.'];
        if ($outcome === 'credited' && in_array($before['status'], CoinPurchase::CREDITED_STATUSES, true)) {
            // Idempotent: the purchase was credited before this run, nothing new was added.
            $message = 'Razorpay confirmed the payment. The coins were already credited; nothing changed.';
        }

        if ($refundResults !== []) {
            $message .= ' Refund requests checked: '.collect($refundResults)->map(fn (int $count, string $result): string => $result.' '.$count)->implode(', ').'.';
        }

        return back()->with($flash, $message);
    }

    public function show(AdminPaymentIndexRequest $request, CoinPurchase $purchase, CoinPurchaseReportService $report): Response
    {
        return Inertia::render('Admin/Payments/Show', $report->detail($purchase, $request->user('admin')) + [
            'filters' => $request->filters(),
        ]);
    }

    public function refund(RefundCoinPurchaseRequest $request, CoinPurchase $purchase, CoinPurchaseRefundService $refunds): RedirectResponse
    {
        self::refuseGooglePlay($purchase);
        try {
            $result = $refunds->request(
                $request,
                $request->user('admin'),
                $purchase,
                (int) $request->integer('amount'),
                $request->string('reason')->trim()->toString(),
                $request->string('idempotency_key')->toString(),
            );
        } catch (PaymentsNotConfigured) {
            return back()->with('error', 'Razorpay is not configured, so refunds cannot be submitted.');
        } catch (RazorpayGatewayException $exception) {
            return back()->with('error', 'Razorpay rejected the refund: '.$exception->getMessage());
        } catch (RazorpayRefundOutcomeUnknown) {
            return back()->with('error', 'The refund outcome could not be confirmed. Check the Razorpay dashboard before trying again; the amount stays reserved meanwhile.');
        }

        if ($result['replayed']) {
            return back()->with('error', 'This refund request was already submitted. Reload the page to see its state.');
        }

        return back()->with('success', 'Refund submitted to Razorpay. Coins are clawed back when the refund.processed webhook arrives.');
    }
}
