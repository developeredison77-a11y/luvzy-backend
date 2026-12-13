<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminCallIndexRequest;
use App\Http\Requests\Admin\EndCallRequest;
use App\Models\CallSession;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\CallSessionReportService;
use App\Services\Calls\CallService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class CallSessionController extends Controller
{
    public function index(AdminCallIndexRequest $request, CallSessionReportService $report): Response
    {
        $filters = $request->filters();
        $sorts = ['created_at' => 'created_at', 'billed_minutes' => 'billed_minutes', 'coins_charged' => 'coins_charged', 'status' => 'status'];

        $calls = $report->query($request->user('admin'), $filters)
            ->orderBy($sorts[$filters['sort'] ?? 'created_at'], $filters['direction'] ?? 'desc')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString()
            ->through(fn (CallSession $call): array => $report->row($call));

        return Inertia::render('Admin/Calls/Index', [
            'calls' => $calls,
            'filters' => $filters,
            'summary' => $report->summary($filters),
            'can' => ['endCall' => $request->user('admin')->hasPermission('calls.end')],
        ]);
    }

    public function show(AdminCallIndexRequest $request, CallSession $call, CallSessionReportService $report): Response
    {
        return Inertia::render('Admin/Calls/Show', $report->detail($call, $request->user('admin')) + [
            'filters' => $request->filters(),
        ]);
    }

    /** Cut a ringing or ongoing call. Billing settles like a normal hang-up; a call that already ended is a 422. */
    public function end(EndCallRequest $request, CallSession $call, CallService $calls, AdminAuditService $audit): RedirectResponse
    {
        $before = (string) $call->status;
        $ended = $calls->endByAdmin($call);

        $audit->record($request, 'calls.ended_by_admin', 'succeeded', $request->user('admin'), CallSession::class, $call->getKey(),
            $request->string('reason')->trim()->toString(),
            ['status' => $before],
            ['status' => $ended->status, 'end_reason' => $ended->end_reason, 'billed_minutes' => $ended->billed_minutes, 'coins_charged' => $ended->coins_charged]);

        return back()->with('success', 'Call ended.');
    }
}
