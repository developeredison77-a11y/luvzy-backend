<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminCallIndexRequest;
use App\Models\CallSession;
use App\Services\Admin\CallSessionReportService;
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
        ]);
    }

    public function show(AdminCallIndexRequest $request, CallSession $call, CallSessionReportService $report): Response
    {
        return Inertia::render('Admin/Calls/Show', $report->detail($call, $request->user('admin')) + [
            'filters' => $request->filters(),
        ]);
    }
}
