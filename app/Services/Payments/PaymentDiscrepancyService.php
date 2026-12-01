<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\PaymentDiscrepancy;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Keeps the findings of `payments:audit-consistency` as reviewable rows (type + purchase or wallet). A finding that is no
 * longer reported is marked resolved with the resolution `cleared_by_audit`, never deleted, and one that comes back is
 * reopened. A finding a person resolved stays resolved while its facts are unchanged and reopens (keeping the earlier resolution in
 * `resolution_history`) when they change. Nothing here touches money.
 */
final class PaymentDiscrepancyService
{
    /** Types whose subject is a wallet; every other type is about a coin purchase. */
    private const WALLET_TYPES = ['wallet_projection_mismatch'];

    private const CHUNK = 500;

    /**
     * @param  array<string, list<int>>  $findings  check type => every subject id found (not the trimmed display list)
     * @return array{opened: int, reopened: int, cleared: int}
     */
    public function sync(array $findings): array
    {
        $startedAt = now();
        $opened = 0;
        $reopened = 0;
        $seen = [];

        foreach ($findings as $type => $ids) {
            $isWallet = in_array($type, self::WALLET_TYPES, true);
            foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
                $details = $isWallet ? $this->walletDetails($chunk) : $this->purchaseDetails($chunk);
                foreach ($chunk as $id) {
                    $subject = ($isWallet ? 'w:' : 'p:').$id;
                    $keys = ['type' => $type, 'subject_key' => $subject];
                    $found = $details[$id] ?? null;
                    $hash = $this->fingerprint($type, $found);
                    $row = PaymentDiscrepancy::query()->where($keys)->first();
                    if ($row === null) {
                        try {
                            $created = PaymentDiscrepancy::query()->create($keys + [
                                'coin_purchase_id' => $isWallet ? null : $id, 'wallet_account_id' => $isWallet ? $id : null,
                                'details' => $found, 'details_hash' => $hash, 'detected_at' => $startedAt, 'last_seen_at' => $startedAt, 'status' => PaymentDiscrepancy::OPEN,
                            ]);
                            $seen[(int) $created->getKey()] = true;
                            $opened++;

                            continue;
                        } catch (UniqueConstraintViolationException) {
                            // A run that overlapped this one inserted it first: treat it as the existing row.
                            $row = PaymentDiscrepancy::query()->where($keys)->firstOrFail();
                        }
                    }

                    $update = ['last_seen_at' => $startedAt];
                    if ($row->status === PaymentDiscrepancy::RESOLVED) {
                        $byPerson = $row->resolution !== PaymentDiscrepancy::CLEARED_BY_AUDIT;
                        $unchanged = ($row->details_hash ?? $this->fingerprint($type, $row->details)) === $hash;
                        if ($byPerson && $unchanged) {
                            // A person already decided about exactly this situation: it stays resolved until the facts change.
                            $row->forceFill($update)->save();
                            $seen[(int) $row->getKey()] = true;

                            continue;
                        }
                        // It came back after the audit cleared it, or the facts changed after a person resolved it: a human has to
                        // look again. What was decided before stays in resolution_history (append-only).
                        $history = (array) ($row->resolution_history ?? []);
                        $history[] = ['resolution' => $row->resolution, 'resolved_by_admin_id' => $row->resolved_by_admin_id, 'resolved_at' => $row->resolved_at?->toIso8601String(), 'reopened_at' => $startedAt->toIso8601String()];
                        $update += [
                            'status' => PaymentDiscrepancy::OPEN, 'resolution' => null, 'resolved_by_admin_id' => null, 'resolved_at' => null,
                            'detected_at' => $startedAt, 'reopened_at' => $startedAt, 'resolution_history' => $history,
                        ];
                        $reopened++;
                    }
                    $row->forceFill($update + ['details' => $found ?? $row->details, 'details_hash' => $found === null ? $row->details_hash : $hash])->save();
                    $seen[(int) $row->getKey()] = true;
                }
            }
        }

        // Not reported in this run any more: cleared by the audit itself (not by a person).
        $cleared = 0;
        PaymentDiscrepancy::query()->whereIn('status', [PaymentDiscrepancy::OPEN, PaymentDiscrepancy::ACKNOWLEDGED])->select('id')->orderBy('id')
            ->chunkById(self::CHUNK, function ($rows) use ($seen, $startedAt, &$cleared): void {
                $gone = $rows->pluck('id')->reject(static fn ($id): bool => isset($seen[(int) $id]))->all();
                if ($gone !== []) {
                    $cleared += PaymentDiscrepancy::query()->whereIn('id', $gone)
                        ->update(['status' => PaymentDiscrepancy::RESOLVED, 'resolution' => PaymentDiscrepancy::CLEARED_BY_AUDIT, 'resolved_at' => $startedAt, 'resolved_by_admin_id' => null, 'updated_at' => $startedAt]);
                }
            });

        return ['opened' => $opened, 'reopened' => $reopened, 'cleared' => $cleared];
    }

    /**
     * What makes a finding "the same situation": the purchase facts as reported, but for a wallet only who owns it and the size of
     * the gap (a mismatch that persists while the wallet keeps being used moves balance and ledger together, which is not news).
     *
     * @param  array<string, mixed>|null  $details
     */
    private function fingerprint(string $type, ?array $details): string
    {
        $details ??= [];
        if (in_array($type, self::WALLET_TYPES, true) && isset($details['balance_units'], $details['ledger_net_units'])) {
            $details = ['user_id' => $details['user_id'] ?? null, 'asset_type' => $details['asset_type'] ?? null, 'gap' => (int) $details['balance_units'] - (int) $details['ledger_net_units']];
        }
        ksort($details);

        return sha1((string) json_encode($details));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function purchaseDetails(array $ids): array
    {
        $purchases = CoinPurchase::query()->whereKey($ids)->get(['id', 'user_id', 'status', 'total_coins', 'amount_minor', 'coins_clawed_back'])->keyBy('id');
        $ledger = WalletLedgerEntry::query()->whereIn('idempotency_key', array_map(static fn (int $id): string => 'coin-purchase:'.$id, $ids))->pluck('units', 'idempotency_key');

        $details = [];
        foreach ($ids as $id) {
            $purchase = $purchases->get($id);
            $details[$id] = $purchase === null
                ? ['purchase_exists' => false]
                : [
                    'user_id' => $purchase->user_id, 'status' => $purchase->status, 'total_coins' => (int) $purchase->total_coins,
                    'amount_minor' => (int) $purchase->amount_minor, 'coins_clawed_back' => (int) $purchase->coins_clawed_back,
                    'ledger_credit_units' => $ledger->has('coin-purchase:'.$id) ? (int) $ledger['coin-purchase:'.$id] : null,
                ];
        }

        return $details;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function walletDetails(array $ids): array
    {
        $wallets = WalletAccount::query()->whereKey($ids)->get(['id', 'user_id', 'asset_type', 'balance_units'])->keyBy('id');
        $net = WalletLedgerEntry::query()->whereIn('wallet_account_id', $ids)->select('wallet_account_id')
            ->selectRaw('SUM(CASE WHEN direction = ? THEN units ELSE -units END) as net', ['credit'])->groupBy('wallet_account_id')->pluck('net', 'wallet_account_id');

        $details = [];
        foreach ($ids as $id) {
            $wallet = $wallets->get($id);
            $details[$id] = $wallet === null ? ['wallet_exists' => false] : [
                'user_id' => $wallet->user_id, 'asset_type' => $wallet->asset_type,
                'balance_units' => (int) $wallet->balance_units, 'ledger_net_units' => (int) ($net[$id] ?? 0),
            ];
        }

        return $details;
    }

    /** Whether the audit counts this discrepancy type in its total (informational types never do). */
    public static function isInformational(string $type): bool
    {
        return in_array($type, PaymentConsistencyAuditService::INFORMATIONAL, true);
    }
}
