<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\RefusesDeletedMembers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdjustWalletRequest;
use App\Http\Requests\Admin\AdminWalletIndexRequest;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\WalletLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class WalletController extends Controller
{
    use RefusesDeletedMembers;

    public function index(AdminWalletIndexRequest $request): Response
    {
        $filters = $request->filters();
        $query = WalletAccount::query()->with('user:id,name')
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $builder->where(static function ($nested) use ($search): void {
                    if (ctype_digit($search)) {
                        $nested->where('wallet_accounts.id', (int) $search)->orWhere('wallet_accounts.user_id', (int) $search);
                    } else {
                        $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                        $nested->whereHas('user', fn ($user) => $user->where('name', 'like', '%'.$term.'%'));
                    }
                });
            })
            ->when($filters['asset_type'] ?? null, fn ($builder, string $asset) => $builder->where('asset_type', $asset));
        $sorts = ['balance_units' => 'balance_units', 'asset_type' => 'asset_type', 'created_at' => 'created_at'];
        $sort = $filters['sort'] ?? 'balance_units';
        $direction = $filters['direction'] ?? 'desc';
        $accounts = (clone $query)->orderBy($sorts[$sort], $direction)->paginate((int) ($filters['per_page'] ?? 10))->withQueryString();

        $balances = WalletAccount::query()->selectRaw('asset_type, unit_code, COUNT(*) as accounts, SUM(balance_units) as units')
            ->groupBy('asset_type', 'unit_code')->get()
            ->map(static fn ($row): array => ['assetType' => $row->asset_type, 'unitCode' => $row->unit_code, 'accounts' => (int) $row->accounts, 'units' => (int) $row->units]);

        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $trendCounts = WalletLedgerEntry::query()
            ->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_ledger_entries.wallet_account_id')
            ->selectRaw('DATE(wallet_ledger_entries.created_at) as day, wallet_accounts.asset_type as asset, wallet_ledger_entries.direction, COUNT(*) as entries')
            ->when($filters['asset_type'] ?? null, fn ($builder, string $asset) => $builder->where('wallet_accounts.asset_type', $asset))
            ->whereBetween('wallet_ledger_entries.created_at', [$from, $to])
            ->groupBy('day', 'asset', 'wallet_ledger_entries.direction')->get();
        $trendLookup = $trendCounts->keyBy(static fn ($row): string => $row->day.'|'.$row->asset.'|'.$row->direction);
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $day = $date->toDateString();
            $row = ['date' => $day];
            foreach (['coins', 'earnings'] as $asset) {
                foreach (['credit', 'debit'] as $movement) {
                    $row[$asset.ucfirst($movement)] = (int) ($trendLookup->get($day.'|'.$asset.'|'.$movement)?->entries ?? 0);
                }
            }
            $trend[] = $row;
        }

        return Inertia::render('Admin/Wallets/Index', [
            'accounts' => $accounts->through(static fn (WalletAccount $wallet): array => [
                'id' => $wallet->id,
                'userId' => $wallet->user_id,
                'userName' => $wallet->user?->name ?? 'Deleted account',
                'assetType' => $wallet->asset_type,
                'unitCode' => $wallet->unit_code,
                'balance' => $wallet->balance_units,
                'isActive' => $wallet->is_active,
                'createdAt' => $wallet->created_at?->toISOString(),
            ]),
            'filters' => $filters,
            'analytics' => [
                'balances' => $balances,
                'trend' => $trend,
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                'inactiveAccounts' => WalletAccount::query()->where('is_active', false)->count(),
            ],
            'can' => ['adjust' => $request->user('admin')?->hasPermission('wallets.adjust') ?? false],
        ]);
    }

    public function show(AdminWalletIndexRequest $request, WalletAccount $wallet): Response
    {
        $filters = $request->filters();
        $wallet->load('user:id,name');
        $direction = $filters['ledger_direction'] ?? null;
        $sort = $filters['ledger_sort'] ?? 'created_at';
        $entries = $wallet->ledgerEntries()->with('actor:id,name')
            ->when($direction, fn ($query, string $value) => $query->where('direction', $value))
            ->when($filters['from'] ?? null, fn ($query) => $query->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay()))
            ->when($filters['to'] ?? null, fn ($query) => $query->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay()))
            ->orderBy($sort, $filters['direction'] ?? 'desc')
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString()
            ->through(static fn (WalletLedgerEntry $entry): array => [
                'id' => $entry->id,
                'direction' => $entry->direction,
                'units' => $entry->units,
                'balanceAfter' => $entry->balance_after,
                'referenceType' => $entry->reference_type,
                'referenceId' => $entry->reference_id,
                'reason' => $entry->reason,
                'actor' => $entry->actor?->name ?? 'System or removed administrator',
                'createdAt' => $entry->created_at?->toISOString(),
            ]);

        return Inertia::render('Admin/Wallets/Show', [
            'wallet' => [
                'id' => $wallet->id,
                'userId' => $wallet->user_id,
                'userName' => $wallet->user?->name ?? 'Deleted account',
                'assetType' => $wallet->asset_type,
                'unitCode' => $wallet->unit_code,
                'balance' => $wallet->balance_units,
                'isActive' => $wallet->is_active,
                'createdAt' => $wallet->created_at?->toISOString(),
            ],
            'entries' => $entries,
            'filters' => $filters,
            'can' => ['adjust' => $request->user('admin')?->hasPermission('wallets.adjust') ?? false],
        ]);
    }

    public function adjust(AdjustWalletRequest $request, WalletAccount $wallet, WalletLedgerService $ledger): RedirectResponse
    {
        $this->refuseDeleted($wallet->user);
        $ledger->adjust(
            $request,
            $request->user('admin'),
            $wallet,
            $request->string('direction')->toString(),
            $request->integer('units'),
            $request->string('idempotency_key')->toString(),
            $request->string('reason')->trim()->toString(),
        );

        return back()->with('success', 'Wallet adjustment recorded in the immutable ledger.');
    }
}
