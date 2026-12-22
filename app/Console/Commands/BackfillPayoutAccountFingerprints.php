<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HostPayoutAccount;
use App\Models\WithdrawalPayoutDetails;
use App\Services\Fraud\PayoutAccountFingerprintService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class BackfillPayoutAccountFingerprints extends Command
{
    protected $signature = 'payouts:fingerprint-backfill {--chunk=200 : Rows read per batch}';

    protected $description = 'Fill account_fingerprint and bank_fingerprint on payout accounts and withdrawal payout snapshots that lack them (idempotent; writes only those columns, changes no bank details)';

    public function handle(): int
    {
        $chunk = max(1, min(1000, (int) $this->option('chunk')));
        $updated = 0;
        $skipped = 0;

        $hasBank = Schema::hasColumn('host_payout_accounts', 'bank_fingerprint');
        HostPayoutAccount::query()->where(function (Builder $query) use ($hasBank): void {
            $query->whereNull('account_fingerprint');
            if ($hasBank) {
                $query->orWhereNull('bank_fingerprint');
            }
        })->chunkById($chunk, function ($accounts) use (&$updated, &$skipped, $hasBank): void {
            foreach ($accounts as $account) {
                $values = $this->values($account, $skipped);
                if ($values === null) {
                    continue;
                }
                $updated += $this->fill('host_payout_accounts', (int) $account->getKey(), $values, $hasBank);
            }
        });

        $snapshotColumns = array_values(array_filter(['account_fingerprint', 'bank_fingerprint'], static fn (string $c): bool => Schema::hasColumn('withdrawal_payout_details', $c)));
        if ($snapshotColumns !== []) {
            WithdrawalPayoutDetails::query()->where(function (Builder $query) use ($snapshotColumns): void {
                foreach ($snapshotColumns as $column) {
                    $query->orWhereNull($column);
                }
            })->chunkById($chunk, function ($rows) use (&$updated, &$skipped, $snapshotColumns): void {
                foreach ($rows as $row) {
                    $values = $this->values($row, $skipped);
                    if ($values === null) {
                        continue;
                    }
                    $updated += $this->fill('withdrawal_payout_details', (int) $row->getKey(), array_intersect_key($values, array_flip($snapshotColumns)), true);
                }
            });
        }

        $this->info(sprintf('%d account(s) fingerprinted, %d skipped.', $updated, $skipped));

        return self::SUCCESS;
    }

    /** @return array{account_fingerprint: string, bank_fingerprint: string}|null null when the row cannot be fingerprinted */
    private function values(Model $row, int &$skipped): ?array
    {
        try {
            // Reading the encrypted attributes decrypts them: a corrupt ciphertext throws here, inside the try.
            $number = (string) $row->account_number;
            $ifsc = (string) $row->ifsc_code;
            $account = PayoutAccountFingerprintService::fingerprint($number, $ifsc);
            $bank = PayoutAccountFingerprintService::bankFingerprint($number, $ifsc);
        } catch (Throwable $exception) {
            // An undecryptable row is skipped: never log the value, only that it failed.
            report($exception);
            $account = null;
            $bank = '';
        }
        if ($account === null || $bank === '') {
            $skipped++;

            return null;
        }

        return ['account_fingerprint' => $account, 'bank_fingerprint' => $bank];
    }

    /**
     * Query builder, not the model: only the fingerprint columns are written, and only where they are still empty
     * (no encrypted attribute, no updated_at, no model hooks, safe to run twice).
     *
     * @param  array<string, string>  $values
     */
    private function fill(string $table, int $id, array $values, bool $hasBank): int
    {
        if (! $hasBank) {
            unset($values['bank_fingerprint']);
        }
        $changed = 0;
        foreach ($values as $column => $value) {
            $changed += DB::table($table)->where('id', $id)->whereNull($column)->update([$column => $value]);
        }

        return $changed > 0 ? 1 : 0;
    }
}
