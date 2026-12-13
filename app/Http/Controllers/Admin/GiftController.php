<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminGiftIndexRequest;
use App\Http\Requests\Admin\ExportGiftsRequest;
use App\Http\Requests\Admin\UpdateGiftCapSettingsRequest;
use App\Models\CallGift;
use App\Models\CoinRevenueSettingRevision;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Admin\GiftReportService;
use App\Services\Calls\GiftAmountPolicy;
use App\Services\Calls\GiftDailyCapService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class GiftController extends Controller
{
    /** Largest CSV export, in rows. Bigger selections are refused so exports stay reviewable. */
    public const EXPORT_ROW_CAP = 10000;

    private const HISTORY_LIMIT = 10;

    public function index(AdminGiftIndexRequest $request, GiftReportService $report, GiftDailyCapService $caps, GiftAmountPolicy $amounts): Response
    {
        $filters = $request->filters();
        $admin = $request->user('admin');

        $gifts = $report->query($filters)
            ->orderByDesc('call_gifts.created_at')->orderByDesc('call_gifts.id')
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString()
            ->through(fn (CallGift $gift): array => $report->row($gift));

        $current = $caps->caps();
        $last = $this->giftRevisions(1)->first();

        return Inertia::render('Admin/Gifts/Index', [
            'gifts' => $gifts,
            'filters' => $filters,
            'summary' => $report->summary($filters),
            'caps' => [
                'min' => (int) config('call_gifts.min_coins'),
                'manualMax' => $amounts->manualMax(),
                'manualMaxCeiling' => GiftAmountPolicy::MANUAL_MAX_CEILING,
                'perSender' => $current['sender'],
                'perPair' => $current['pair'],
                'defaults' => [
                    'manualMax' => (int) config('call_gifts.manual_max_coins'),
                    'perSender' => (int) config('call_gifts.daily_cap_per_sender_coins'),
                    'perPair' => (int) config('call_gifts.daily_cap_per_pair_coins'),
                ],
                'lastChange' => $last === null ? null : ['by' => $last['by'], 'at' => $last['at'], 'reason' => $last['reason']],
                'history' => $this->giftRevisions(self::HISTORY_LIMIT)->all(),
            ],
            'can' => [
                'export' => $admin->hasPermission('exports.create'),
                'manageCaps' => $admin->hasPermission('gifts.settings.manage'),
            ],
        ]);
    }

    public function export(ExportGiftsRequest $request, GiftReportService $report, AdminAuditService $audit): StreamedResponse
    {
        $filters = $request->filters();
        $query = $report->query($filters);

        // Count through a light id-only query first, so an oversized selection is refused before any row is loaded.
        abort_if((clone $query)->toBase()->cloneWithout(['columns'])->cloneWithoutBindings(['select'])->limit(self::EXPORT_ROW_CAP + 1)->pluck('call_gifts.id')->count() > self::EXPORT_ROW_CAP, 413, 'Narrow the filters to export at most '.number_format(self::EXPORT_ROW_CAP).' gift rows.');

        $rows = $query->orderByDesc('call_gifts.created_at')->orderByDesc('call_gifts.id')->limit(self::EXPORT_ROW_CAP)->get()
            ->map(fn (CallGift $gift): array => $report->row($gift));

        $audit->record(
            $request,
            'gifts.export',
            'succeeded',
            $request->user('admin'),
            CallGift::class,
            null,
            $request->string('reason')->trim()->toString(),
            null,
            ['row_count' => $rows->count(), 'filters' => $filters],
        );

        return response()->streamDownload(static function () use ($rows): void {
            $output = fopen('php://output', 'w');
            $write = static function (array $cells) use ($output): void {
                fputcsv($output, array_map(static fn (mixed $cell): string => self::csvSafe($cell), $cells), ',', '"', '\\', "\r\n");
            };
            $write(['id', 'created_at', 'sender_id', 'sender_name', 'recipient_id', 'recipient_name', 'call_id', 'coins', 'host_paise', 'gross_paise', 'platform_paise', 'from_request', 'request_id']);
            foreach ($rows as $row) {
                $write([
                    $row['id'], $row['createdAt'], $row['sender']['id'], $row['sender']['name'], $row['recipient']['id'], $row['recipient']['name'],
                    $row['callId'], $row['coins'], $row['hostPaise'], $row['grossPaise'], $row['platformPaise'], $row['fromRequest'] ? 'yes' : 'no', $row['requestId'],
                ]);
            }
            fclose($output);
        }, 'luvzy-gifts-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function updateSettings(UpdateGiftCapSettingsRequest $request, CoinRevenueSettingsService $settings, GiftDailyCapService $caps, GiftAmountPolicy $amounts, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validated();
        $admin = $request->user('admin');
        $reason = trim((string) $data['reason']);
        $perSender = (int) $data['per_sender_coins'];
        $perPair = (int) $data['per_pair_coins'];
        $manualMax = isset($data['manual_max_coins']) ? (int) $data['manual_max_coins'] : null;

        DB::transaction(function () use ($settings, $caps, $amounts, $audit, $request, $admin, $reason, $perSender, $perPair, $manualMax): void {
            $before = $caps->caps();
            $manualBefore = $amounts->manualMax();
            $now = Carbon::now();
            $senderRevision = $settings->record(GiftDailyCapService::KEY_SENDER, GiftDailyCapService::CATEGORY, $perSender, 'integer', $now, true, $admin->id, $reason);
            $pairRevision = $settings->record(GiftDailyCapService::KEY_PAIR, GiftDailyCapService::CATEGORY, $perPair, 'integer', $now, true, $admin->id, $reason);
            // Only a real change of the manual maximum gets a revision, so a caps-only save leaves its history alone.
            $manualRevision = $manualMax !== null && $manualMax !== $manualBefore
                ? $settings->record(GiftAmountPolicy::KEY_MANUAL_MAX, GiftDailyCapService::CATEGORY, $manualMax, 'integer', $now, true, $admin->id, $reason)
                : null;
            $audit->record(
                $request,
                'gifts.caps_updated',
                'succeeded',
                $admin,
                CoinRevenueSettingRevision::class,
                null,
                $reason,
                ['per_sender_coins' => $before['sender'], 'per_pair_coins' => $before['pair']] + ($manualMax === null ? [] : ['manual_max_coins' => $manualBefore]),
                ['per_sender_coins' => $perSender, 'per_pair_coins' => $perPair, 'effective_from' => $now->toIso8601String(), 'sender_revision_id' => $senderRevision->id, 'pair_revision_id' => $pairRevision->id]
                    + ($manualMax === null ? [] : ['manual_max_coins' => $manualMax, 'manual_max_revision_id' => $manualRevision?->id]),
            );
        });

        return back()->with('success', 'Gift limits saved. They apply to the next gift sent.');
    }

    /**
     * Newest first revisions of the two cap keys.
     *
     * @return Collection<int, array{id:int,key:string,value:int,by:?string,at:?string,reason:?string}>
     */
    private function giftRevisions(int $limit): Collection
    {
        return CoinRevenueSettingRevision::query()
            ->with('updatedBy:id,name')
            ->whereIn('setting_key', [GiftDailyCapService::KEY_SENDER, GiftDailyCapService::KEY_PAIR, GiftAmountPolicy::KEY_MANUAL_MAX])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(static fn (CoinRevenueSettingRevision $revision): array => [
                'id' => $revision->id,
                'key' => match ($revision->setting_key) {
                    GiftDailyCapService::KEY_SENDER => 'per_sender',
                    GiftAmountPolicy::KEY_MANUAL_MAX => 'manual_max',
                    default => 'per_pair',
                },
                'value' => (int) $revision->setting_value,
                'by' => $revision->updatedBy?->name,
                'at' => $revision->created_at?->toISOString(),
                'reason' => $revision->change_reason,
            ]);
    }

    /** Neutralises spreadsheet formulas in exported text. */
    private static function csvSafe(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }
}
