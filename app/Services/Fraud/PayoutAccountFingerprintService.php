<?php

declare(strict_types=1);

namespace App\Services\Fraud;

use App\Models\HostPayoutAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keyed hashes (HMAC-SHA256) of a payout account number with its IFSC (account fingerprint) and with its bank code only
 * (bank fingerprint: the first 4 IFSC characters, so the same account at another branch still matches). They let a bank
 * account shared by several hosts be found although the columns are encrypted. The raw values are hashed and dropped:
 * only the fingerprints are stored or returned. Uses the same key as the referral risk signals (`referrals.signal_key`).
 */
final class PayoutAccountFingerprintService
{
    /** Hosts listed at most, so the review panel stays small. */
    private const MAX_HOSTS = 50;

    /** The host's own past snapshots that are compared (a changed account is still remembered). */
    private const MAX_OWN_SNAPSHOTS = 20;

    /** @var array<string, bool> */
    private static array $columns = [];

    /** HMAC of the normalised account number and IFSC, or null when either is empty. */
    public static function fingerprint(string $accountNumber, string $ifsc): ?string
    {
        $number = preg_replace('/\D+/', '', $accountNumber) ?? '';
        $ifsc = strtoupper(preg_replace('/\s+/', '', $ifsc) ?? '');
        if ($number === '' || $ifsc === '') {
            return null;
        }

        return hash_hmac('sha256', 'payout_account|'.$number.'|'.$ifsc, (string) config('referrals.signal_key'));
    }

    /**
     * HMAC of the normalised account number and the bank code (first 4 characters of the IFSC), domain-separated from
     * {@see self::fingerprint()}. Returns '' (never a valid hash) when the number or the bank code is empty: treat '' as none.
     */
    public static function bankFingerprint(string $number, string $ifsc): string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        $bank = substr(strtoupper(preg_replace('/\s+/', '', $ifsc) ?? ''), 0, 4);
        if ($digits === '' || strlen($bank) < 4) {
            return '';
        }

        return hash_hmac('sha256', 'payout_bank|'.$digits.'|'.$bank, (string) config('referrals.signal_key'));
    }

    /** The fingerprint of a saved account (decrypts its two columns in memory only). */
    public static function forAccount(HostPayoutAccount $account): ?string
    {
        return self::fingerprint((string) $account->account_number, (string) $account->ifsc_code);
    }

    /** The bank fingerprint of a saved account, or null when it cannot be computed. */
    public static function bankForAccount(HostPayoutAccount $account): ?string
    {
        $value = self::bankFingerprint((string) $account->account_number, (string) $account->ifsc_code);

        return $value === '' ? null : $value;
    }

    /**
     * Other hosts whose payout account (current account or a withdrawal snapshot) has the same account or bank
     * fingerprint as this host's current account or her own past snapshots.
     *
     * @return list<int>
     */
    public function sharedHostIds(int $hostId): array
    {
        $columns = ['account_fingerprint'];
        if (self::hasColumn('host_payout_accounts', 'bank_fingerprint')) {
            $columns[] = 'bank_fingerprint';
        }
        $accounts = [];
        $banks = [];
        $own = HostPayoutAccount::query()->where('user_id', $hostId)->first($columns);
        if ($own !== null) {
            $accounts[] = $own->account_fingerprint;
            $banks[] = $own->bank_fingerprint ?? null;
        }
        $snapshots = self::snapshotColumns();
        if ($snapshots !== []) {
            $mine = DB::table('withdrawal_payout_details as d')->join('withdrawal_requests as r', 'r.id', '=', 'd.withdrawal_request_id')
                ->where('r.user_id', $hostId)->orderByDesc('d.id')->limit(self::MAX_OWN_SNAPSHOTS)->get(array_map(static fn (string $c): string => 'd.'.$c, $snapshots));
            foreach ($mine as $row) {
                $accounts[] = $row->account_fingerprint ?? null;
                $banks[] = $row->bank_fingerprint ?? null;
            }
        }
        $accounts = self::clean($accounts);
        $banks = self::clean($banks);
        if ($accounts === [] && $banks === []) {
            return [];
        }

        $hosts = [];
        $accountColumn = fn ($query, string $table) => $query->where(function ($inner) use ($accounts, $banks, $table): void {
            if ($accounts !== []) {
                $inner->whereIn($table.'.account_fingerprint', $accounts);
            }
            if ($banks !== [] && self::hasColumn($table === 'd' ? 'withdrawal_payout_details' : 'host_payout_accounts', 'bank_fingerprint')) {
                $inner->orWhereIn($table.'.bank_fingerprint', $banks);
            }
        });
        $found = $accountColumn(DB::table('host_payout_accounts as d'), 'd')->where('d.user_id', '<>', $hostId)->orderBy('d.user_id')->limit(self::MAX_HOSTS)->pluck('d.user_id');
        foreach ($found as $id) {
            $hosts[(int) $id] = true;
        }
        if ($snapshots !== []) {
            $found = $accountColumn(DB::table('withdrawal_payout_details as d')->join('withdrawal_requests as r', 'r.id', '=', 'd.withdrawal_request_id'), 'd')
                ->where('r.user_id', '<>', $hostId)->whereNotNull('r.user_id')->distinct()->orderBy('r.user_id')->limit(self::MAX_HOSTS)->pluck('r.user_id');
            foreach ($found as $id) {
                $hosts[(int) $id] = true;
            }
        }
        $ids = array_keys($hosts);
        sort($ids);

        return array_slice($ids, 0, self::MAX_HOSTS);
    }

    /** @return list<string> the fingerprint columns of withdrawal_payout_details that exist */
    private static function snapshotColumns(): array
    {
        return array_values(array_filter(['account_fingerprint', 'bank_fingerprint'], static fn (string $c): bool => self::hasColumn('withdrawal_payout_details', $c)));
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string>
     */
    private static function clean(array $values): array
    {
        return array_values(array_unique(array_filter($values, static fn (mixed $v): bool => is_string($v) && $v !== '')));
    }

    private static function hasColumn(string $table, string $column): bool
    {
        return self::$columns[$table.'.'.$column] ??= Schema::hasColumn($table, $column);
    }
}
