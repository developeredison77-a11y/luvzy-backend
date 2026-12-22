<?php

declare(strict_types=1);

namespace App\Services\Fraud;

use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Referrals\UserRiskSignalRecorder;

/**
 * Compares a host with the members who paid her (gifts, calls) through the keyed hashes in `user_risk_signals` only.
 * Returns link kinds, never values. A link is a review hint (a collusion signal), never a block.
 */
final class HostPayerLinkService
{
    public const SHARED_DEVICE = 'shared_device';

    public const SHARED_SIGNUP_IP = 'shared_signup_ip';

    public const PAYER_CONTACT_IS_HOST_PHONE = 'payer_contact_is_host_phone';

    /** Payers compared per query, so no IN list grows without limit. */
    private const CHUNK = 200;

    /**
     * @param  list<int>  $payerIds
     * @return array<int, list<string>> payer id => link kinds (payers with no link get an empty list)
     */
    public function linksFor(int $hostId, array $payerIds): array
    {
        $payerIds = array_values(array_unique(array_filter(array_map('intval', $payerIds), static fn (int $id): bool => $id > 0 && $id !== $hostId)));
        $links = array_fill_keys($payerIds, []);
        if ($payerIds === []) {
            return $links;
        }

        $host = [];
        foreach (UserRiskSignal::query()->where('user_id', $hostId)->whereIn('kind', [UserRiskSignal::DEVICE, UserRiskSignal::SIGNUP_IP])->get(['kind', 'value_hmac']) as $row) {
            $host[$row->kind][$row->value_hmac] = true;
        }

        $phone = User::query()->whereKey($hostId)->value('phone_number');
        $phoneHash = is_string($phone) && $phone !== '' ? UserRiskSignalRecorder::fingerprint(UserRiskSignal::PAY_CONTACT, $phone) : null;

        $kinds = [UserRiskSignal::DEVICE => self::SHARED_DEVICE, UserRiskSignal::SIGNUP_IP => self::SHARED_SIGNUP_IP];
        foreach (array_chunk($payerIds, self::CHUNK) as $chunk) {
            $rows = UserRiskSignal::query()->whereIn('user_id', $chunk)
                ->whereIn('kind', [UserRiskSignal::DEVICE, UserRiskSignal::SIGNUP_IP, UserRiskSignal::PAY_CONTACT])->get(['user_id', 'kind', 'value_hmac']);
            foreach ($rows as $row) {
                $payer = (int) $row->user_id;
                if (isset($kinds[$row->kind]) && isset($host[$row->kind][$row->value_hmac])) {
                    $links[$payer][] = $kinds[$row->kind];
                } elseif ($row->kind === UserRiskSignal::PAY_CONTACT && $phoneHash !== null && hash_equals($phoneHash, (string) $row->value_hmac)) {
                    $links[$payer][] = self::PAYER_CONTACT_IS_HOST_PHONE;
                }
            }
        }

        foreach ($links as $payer => $found) {
            $found = array_values(array_unique($found));
            sort($found);
            $links[$payer] = $found;
        }

        return $links;
    }
}
