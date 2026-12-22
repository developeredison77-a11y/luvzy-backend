<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminCoinPackageIndexRequest;
use App\Http\Requests\Admin\ReorderCoinPackageRequest;
use App\Http\Requests\Admin\SaveCoinPackageRequest;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Services\Admin\AdminAuditService;
use App\Support\CoinPackageImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class CoinPackageController extends Controller
{
    public function index(AdminCoinPackageIndexRequest $request): Response
    {
        $filters = $request->filters();
        $defaultRange = ['from' => now()->subDays(29)->toDateString(), 'to' => now()->toDateString()];
        $from = Carbon::parse($filters['from'] ?? $defaultRange['from'])->startOfDay();
        $to = Carbon::parse($filters['to'] ?? $defaultRange['to'])->endOfDay();
        $today = now()->toDateString();
        $baseQuery = CoinPackage::query()
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $builder->where(static fn ($nested) => $nested->where('name', 'like', '%'.$term.'%')->orWhere('code', 'like', '%'.$term.'%'));
            })
            ->whereBetween('created_at', [$from, $to]);
        $query = clone $baseQuery;
        $query->when($filters['status'] ?? null, function ($builder, string $status) use ($today): void {
            match ($status) {
                'disabled' => $builder->where('is_active', false),
                'scheduled' => $builder->where('is_active', true)->whereDate('available_from', '>', $today),
                'expired' => $builder->where('is_active', true)->whereNotNull('available_until')->whereDate('available_until', '<', $today),
                'available' => $builder->where('is_active', true)
                    ->where(fn ($nested) => $nested->whereNull('available_from')->orWhereDate('available_from', '<=', $today))
                    ->where(fn ($nested) => $nested->whereNull('available_until')->orWhereDate('available_until', '>=', $today)),
            };
        });
        $sortColumns = ['name' => 'name', 'price_minor' => 'price_minor', 'coin_amount' => 'coin_amount', 'display_order' => 'display_order', 'created_at' => 'created_at'];
        $sort = $filters['sort'] ?? 'display_order';
        $direction = $filters['direction'] ?? 'asc';
        $packages = (clone $query)->orderBy($sortColumns[$sort], $direction)->orderBy('id', $direction)
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString();
        $availabilityRows = (clone $baseQuery)
            ->selectRaw("CASE WHEN is_active = 0 THEN 'disabled' WHEN DATE(available_from) > ? THEN 'scheduled' WHEN DATE(available_until) < ? THEN 'expired' ELSE 'available' END as availability, COUNT(*) as total", [$today, $today])
            ->groupBy('availability')
            ->get();
        $availability = collect(['available', 'scheduled', 'expired', 'disabled'])
            ->mapWithKeys(fn (string $status): array => [$status => (int) ($availabilityRows->firstWhere('availability', $status)->total ?? 0)]);
        $dailyCounts = (clone $baseQuery)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->keyBy(static fn ($row): string => (string) $row->day);
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $key = $date->toDateString();
            $trend[] = ['date' => $key, 'packages' => (int) ($dailyCounts->get($key)->total ?? 0)];
        }

        $usedDisplayOrders = array_fill_keys(CoinPackage::query()->pluck('display_order')->map(static fn ($order): int => (int) $order)->all(), true);
        $nextDisplayOrder = 0;
        while ($nextDisplayOrder <= 65_535 && isset($usedDisplayOrders[$nextDisplayOrder])) {
            $nextDisplayOrder++;
        }
        $nextDisplayOrder = min($nextDisplayOrder, 65_535);

        return Inertia::render('Admin/CoinPackages/Index', [
            'packages' => $packages->through(static fn (CoinPackage $package): array => [
                'id' => $package->id,
                'code' => $package->code,
                'name' => $package->name,
                'coinAmount' => $package->coin_amount,
                'bonusCoins' => $package->bonus_coins,
                'priceMinor' => $package->price_minor,
                'currencyCode' => $package->currency_code,
                'isActive' => $package->is_active,
                'availabilityStatus' => ! $package->is_active
                    ? 'disabled'
                    : ($package->available_from?->toDateString() > $today
                        ? 'scheduled'
                        : ($package->available_until !== null && $package->available_until->toDateString() < $today ? 'expired' : 'available')),
                'availableFrom' => $package->available_from?->toISOString(),
                'availableUntil' => $package->available_until?->toISOString(),
                'displayOrder' => $package->display_order,
                'promotionalLabel' => $package->promotional_label,
                'imageUrl' => CoinPackageImage::url($package->image_path),
                'isFirstPurchaseOnly' => $package->is_first_purchase_only,
            ]),
            'filters' => [...$filters, 'from' => $from->toDateString(), 'to' => $to->toDateString()],
            'nextDisplayOrder' => $nextDisplayOrder,
            'analytics' => [
                'summary' => [
                    'total' => $availability->sum(),
                    'available' => $availability['available'],
                    'scheduled' => $availability['scheduled'],
                    'expired' => $availability['expired'],
                    'disabled' => $availability['disabled'],
                ],
                'availability' => $availability->map(static fn (int $count, string $status): array => ['status' => $status, 'count' => $count])->values(),
                'trend' => $trend,
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                'defaultRange' => $defaultRange,
                'timezone' => config('app.timezone'),
                'purchaseMetricsAvailable' => false,
            ],
        ]);
    }

    public function show(CoinPackage $package): Response
    {
        $today = now()->toDateString();
        $availabilityStatus = ! $package->is_active
            ? 'disabled'
            : ($package->available_from?->toDateString() > $today
                ? 'scheduled'
                : ($package->available_until !== null && $package->available_until->toDateString() < $today ? 'expired' : 'available'));

        return Inertia::render('Admin/CoinPackages/Show', [
            'package' => [
                'id' => $package->id,
                'code' => $package->code,
                'name' => $package->name,
                'coinAmount' => $package->coin_amount,
                'bonusCoins' => $package->bonus_coins,
                'priceMinor' => $package->price_minor,
                'currencyCode' => $package->currency_code,
                'isActive' => $package->is_active,
                'availabilityStatus' => $availabilityStatus,
                'availableFrom' => $package->available_from?->toDateString(),
                'availableUntil' => $package->available_until?->toDateString(),
                'displayOrder' => $package->display_order,
                'promotionalLabel' => $package->promotional_label,
                'imageUrl' => CoinPackageImage::url($package->image_path),
                'isFirstPurchaseOnly' => $package->is_first_purchase_only,
                'createdAt' => $package->created_at?->toISOString(),
                'updatedAt' => $package->updated_at?->toISOString(),
            ],
        ]);
    }

    public function reorder(ReorderCoinPackageRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $packageId = (int) $request->validated('package_id');
        $targetId = (int) $request->validated('target_id');
        $placement = $request->validated('placement');

        DB::transaction(function () use ($request, $audit, $packageId, $targetId, $placement): void {
            $packages = CoinPackage::query()
                ->orderBy('display_order')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'display_order']);

            if ($packages->count() > 65_536) {
                throw ValidationException::withMessages(['package_id' => 'The package catalog exceeds the supported listing-position range.']);
            }

            $orderedIds = $packages->map(static fn (CoinPackage $package): int => (int) $package->id)->all();
            $originalIndex = array_search($packageId, $orderedIds, true);
            $targetIndex = array_search($targetId, $orderedIds, true);
            if ($originalIndex === false || $targetIndex === false) {
                throw ValidationException::withMessages(['package_id' => 'The selected package order is no longer current. Refresh and try again.']);
            }

            $previousOrder = (int) $packages->firstWhere('id', $packageId)->display_order;
            array_splice($orderedIds, $originalIndex, 1);
            $targetIndex = array_search($targetId, $orderedIds, true);
            array_splice($orderedIds, $targetIndex + ($placement === 'after' ? 1 : 0), 0, [$packageId]);

            $newOrder = array_search($packageId, $orderedIds, true);
            $case = 'CASE id '.collect($orderedIds)
                ->values()
                ->map(static fn (int $id, int $order): string => 'WHEN '.$id.' THEN '.$order)
                ->implode(' ').' END';
            DB::table('coin_packages')->whereIn('id', $orderedIds)->update([
                'display_order' => DB::raw($case),
                'updated_at' => now(),
            ]);

            $audit->record(
                $request,
                'coin_packages.reordered',
                'succeeded',
                $request->user('admin'),
                CoinPackage::class,
                $packageId,
                'Reordered package listing positions in the catalog.',
                ['display_order' => $previousOrder],
                ['display_order' => $newOrder, 'target_package_id' => $targetId, 'placement' => $placement],
            );
        });

        $filters = array_intersect_key($request->query(), array_flip(['search', 'status', 'from', 'to', 'per_page']));

        return redirect()->route('admin.coin-packages.index', [
            ...$filters,
            'sort' => 'display_order',
            'direction' => 'asc',
        ])->with('success', 'Package listing position updated.');
    }

    public function store(SaveCoinPackageRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->safe()->except(['reason', 'image', 'remove_image', 'confirm_negative_margin']);
        $data['currency_code'] = 'INR';
        $encoded = $request->file('image') === null ? null : CoinPackageImage::encode($request->file('image'));
        $stored = null;
        try {
            DB::transaction(function () use ($request, $audit, $data, $encoded, &$stored): void {
                $package = CoinPackage::query()->create($data);
                if ($encoded !== null) {
                    $stored = CoinPackageImage::put($package->id, $encoded);
                    $package->forceFill(['image_path' => $stored])->save();
                }
                $audit->record($request, 'coin_packages.created', 'succeeded', $request->user('admin'), CoinPackage::class, $package->id, $request->string('reason')->trim()->toString(), null, $this->safeValues($package));
                $this->auditNegativeMargin($request, $audit, $package->id);
            });
        } catch (Throwable $e) {
            // The transaction rolled back: the file just written has no row, so it must not stay behind.
            CoinPackageImage::delete($stored);
            throw $e;
        }

        return back()->with('success', 'Coin package created. Existing purchases are not changed by future package edits.');
    }

    public function update(SaveCoinPackageRequest $request, CoinPackage $package, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->safe()->except(['reason', 'image', 'remove_image', 'confirm_negative_margin']);
        unset($data['currency_code']);
        $encoded = $request->file('image') === null ? null : CoinPackageImage::encode($request->file('image'));
        $removeImage = $encoded === null && $request->boolean('remove_image');
        $stored = null;
        try {
            DB::transaction(function () use ($request, $audit, $package, $data, $encoded, $removeImage, &$stored): void {
                $locked = CoinPackage::query()->lockForUpdate()->findOrFail($package->getKey());
                $before = $this->safeValues($locked);
                $oldPath = $locked->image_path;
                $locked->fill($data);
                if ($encoded !== null) {
                    $stored = CoinPackageImage::put($locked->id, $encoded);
                    $locked->image_path = $stored;
                } elseif ($removeImage) {
                    $locked->image_path = null;
                }
                $locked->save();
                // The old file goes only once the new state is committed; a rollback keeps it (and drops the new one below).
                if ($oldPath !== null && $oldPath !== $locked->image_path) {
                    DB::afterCommit(static fn () => CoinPackageImage::delete($oldPath));
                }
                $reason = $request->string('reason')->trim()->toString();
                $audit->record($request, 'coin_packages.updated', 'succeeded', $request->user('admin'), CoinPackage::class, $locked->id, $reason, $before, $this->safeValues($locked));
                $this->auditNegativeMargin($request, $audit, $locked->id);

                // Orders already created for the old terms must not be paid under the new ones: close the open, uncredited
                // ones (no money moves; an authorized payment on a closed order is never captured, a captured one still credits).
                // The image is not an order term.
                if ($this->changesOpenOrderTerms($before, $locked)) {
                    $expired = $this->expireOpenOrders($locked);
                    if ($expired > 0) {
                        $audit->record($request, 'coin_packages.open_orders_expired', 'succeeded', $request->user('admin'), CoinPackage::class, $locked->id, $reason, null, ['orders_expired' => $expired]);
                    }
                }
            });
        } catch (Throwable $e) {
            CoinPackageImage::delete($stored);
            throw $e;
        }

        return back()->with('success', 'Coin package updated for future purchases.');
    }

    /** Records that an administrator saved this package knowing the coin economy has no margin (see CoinMarginGuard). */
    private function auditNegativeMargin(SaveCoinPackageRequest $request, AdminAuditService $audit, int $packageId): void
    {
        $margin = $request->confirmedNegativeMargin();
        if ($margin !== null) {
            $audit->record($request, 'coin_packages.negative_margin_confirmed', 'succeeded', $request->user('admin'), CoinPackage::class, $packageId, $request->string('reason')->trim()->toString(), null, ['confirm_negative_margin' => true] + $margin);
        }
    }

    /** @param array<string, mixed> $before */
    private function changesOpenOrderTerms(array $before, CoinPackage $package): bool
    {
        if ($before['is_active'] && ! $package->is_active) {
            return true;
        }
        foreach (['price_minor', 'coin_amount', 'bonus_coins', 'currency_code'] as $field) {
            if ($before[$field] !== $package->{$field}) {
                return true;
            }
        }

        return false;
    }

    /** Must run inside a transaction holding the package lock. Returns how many orders were closed. */
    private function expireOpenOrders(CoinPackage $package): int
    {
        $open = [CoinPurchase::CREATED, CoinPurchase::PROCESSING, CoinPurchase::FAILED];
        $ids = CoinPurchase::query()->where('coin_package_id', $package->getKey())->where('provider', 'razorpay')
            ->whereIn('status', $open)->orderBy('id')->lockForUpdate()->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        // Status re-checked in the UPDATE itself, on rows locked above.
        return CoinPurchase::query()->whereIn('id', $ids->all())->whereIn('status', $open)->update(['status' => CoinPurchase::EXPIRED, 'updated_at' => now()]);
    }

    private function safeValues(CoinPackage $package): array
    {
        return $package->only(['code', 'name', 'coin_amount', 'bonus_coins', 'price_minor', 'currency_code', 'is_active', 'available_from', 'available_until', 'display_order', 'promotional_label', 'is_first_purchase_only', 'image_path']);
    }
}
