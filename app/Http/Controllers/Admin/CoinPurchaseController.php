<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminPaymentIndexRequest;
use App\Http\Requests\Admin\RefundCoinPurchaseRequest;
use App\Models\CoinPurchase;
use App\Services\Admin\CoinPurchaseReportService;
use App\Services\Payments\CoinPurchaseRefundService;
use App\Services\Payments\PaymentsNotConfigured;
use App\Services\Payments\RazorpayGatewayException;
use App\Services\Payments\RazorpayRefundOutcomeUnknown;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class CoinPurchaseController extends Controller
{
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
            'can' => ['refund' => $admin->hasPermission('payments.refund')],
        ]);
    }

    public function show(AdminPaymentIndexRequest $request, CoinPurchase $purchase, CoinPurchaseReportService $report): Response
    {
        return Inertia::render('Admin/Payments/Show', $report->detail($purchase, $request->user('admin')) + [
            'filters' => $request->filters(),
        ]);
    }

    public function refund(RefundCoinPurchaseRequest $request, CoinPurchase $purchase, CoinPurchaseRefundService $refunds): RedirectResponse
    {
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
