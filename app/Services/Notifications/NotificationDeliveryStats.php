<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Counts from `notification_deliveries` for the admin pages. There is no "delivered" count: `accepted` means FCM
 * answered 2xx, and `opened` / `clicked` come only from client reports.
 *
 * Shape of one row: recipients, stored (in-app row written), skipped (nothing stored), queued, accepted, failed,
 * pushSkipped (stored but no push), opened, clicked.
 */
final class NotificationDeliveryStats
{
    private const SELECT = "COUNT(*) AS recipients,
        SUM(CASE WHEN d.in_app_status = 'stored' THEN 1 ELSE 0 END) AS stored_count,
        SUM(CASE WHEN d.in_app_status = 'skipped' THEN 1 ELSE 0 END) AS skipped,
        SUM(CASE WHEN d.push_status IN ('queued', 'sending') THEN 1 ELSE 0 END) AS queued,
        SUM(CASE WHEN d.push_status = 'accepted' THEN 1 ELSE 0 END) AS accepted,
        SUM(CASE WHEN d.push_status = 'failed' THEN 1 ELSE 0 END) AS failed,
        SUM(CASE WHEN d.in_app_status = 'stored' AND d.push_status = 'skipped' THEN 1 ELSE 0 END) AS push_skipped,
        SUM(CASE WHEN d.opened_at IS NOT NULL THEN 1 ELSE 0 END) AS opened,
        SUM(CASE WHEN d.clicked_at IS NOT NULL THEN 1 ELSE 0 END) AS clicked";

    /** @return array<string, int> */
    public static function empty(): array
    {
        return ['recipients' => 0, 'stored' => 0, 'skipped' => 0, 'queued' => 0, 'accepted' => 0, 'failed' => 0, 'pushSkipped' => 0, 'opened' => 0, 'clicked' => 0];
    }

    /**
     * @param  list<int>  $campaignIds
     * @return array<int, array<string, int>> campaign id => counts
     */
    public function forCampaigns(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }
        $rows = DB::table('notification_deliveries as d')
            ->whereIn('d.campaign_id', $campaignIds)
            ->selectRaw('d.campaign_id AS group_id, '.self::SELECT)
            ->groupBy('d.campaign_id')->get();

        return $this->index($rows, $campaignIds);
    }

    /**
     * @param  list<int>  $campaignIds
     * @return array<int, array<string, int>> run id => counts, for the runs of the given campaigns
     */
    public function forRuns(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $rows = DB::table('notification_deliveries as d')
            ->whereIn('d.campaign_run_id', $runIds)
            ->selectRaw('d.campaign_run_id AS group_id, '.self::SELECT)
            ->groupBy('d.campaign_run_id')->get();

        return $this->index($rows, $runIds);
    }

    /**
     * Campaign templates: counts of every campaign that was sent from the template.
     *
     * @param  list<int>  $templateIds
     * @return array<int, array<string, int>> template id => counts
     */
    public function forTemplates(array $templateIds): array
    {
        if ($templateIds === []) {
            return [];
        }
        $rows = DB::table('notification_deliveries as d')
            ->join('notification_campaigns as c', 'c.id', '=', 'd.campaign_id')
            ->whereIn('c.template_id', $templateIds)
            ->selectRaw('c.template_id AS group_id, '.self::SELECT)
            ->groupBy('c.template_id')->get();

        return $this->index($rows, $templateIds);
    }

    /**
     * Automatic types, by template key, optionally only deliveries created since a moment.
     *
     * @param  list<string>  $keys
     * @return array<string, array<string, int>> key => counts
     */
    public function forAutomatic(array $keys, ?CarbonInterface $since = null): array
    {
        $result = array_fill_keys($keys, self::empty());
        if ($keys === []) {
            return $result;
        }
        $rows = DB::table('notification_deliveries as d')
            ->where('d.source', 'automatic')->whereIn('d.template_key', $keys)
            ->when($since, fn ($query) => $query->where('d.created_at', '>=', $since))
            ->selectRaw('d.template_key AS group_id, '.self::SELECT)
            ->groupBy('d.template_key')->get();
        foreach ($rows as $row) {
            $result[(string) $row->group_id] = $this->counts($row);
        }

        return $result;
    }

    /**
     * Why recipients were skipped, most common first.
     *
     * @return array<string, int> skip reason => count
     */
    public function skipReasons(int $campaignId, ?int $runId = null): array
    {
        return DB::table('notification_deliveries')
            ->where('campaign_id', $campaignId)
            ->when($runId !== null, fn ($query) => $query->where('campaign_run_id', $runId))
            ->whereNotNull('skip_reason')
            ->selectRaw('skip_reason, COUNT(*) AS n')->groupBy('skip_reason')->orderByDesc('n')
            ->pluck('n', 'skip_reason')->map(fn ($n): int => (int) $n)->all();
    }

    /**
     * @param  iterable<object>  $rows
     * @param  list<int>  $ids
     * @return array<int, array<string, int>>
     */
    private function index(iterable $rows, array $ids): array
    {
        $result = array_fill_keys($ids, self::empty());
        foreach ($rows as $row) {
            $result[(int) $row->group_id] = $this->counts($row);
        }

        return $result;
    }

    /** @return array<string, int> */
    private function counts(object $row): array
    {
        return [
            'recipients' => (int) $row->recipients, 'stored' => (int) $row->stored_count, 'skipped' => (int) $row->skipped,
            'queued' => (int) $row->queued, 'accepted' => (int) $row->accepted, 'failed' => (int) $row->failed,
            'pushSkipped' => (int) $row->push_skipped, 'opened' => (int) $row->opened, 'clicked' => (int) $row->clicked,
        ];
    }
}
