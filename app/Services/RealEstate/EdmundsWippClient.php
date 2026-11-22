<?php

namespace App\Services\RealEstate;

use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Facades\Http;

/**
 * Reads a municipal tax account from an Edmunds GovTech WIPP portal (used by many NJ tax collectors), the same public
 * data the "View taxes" page shows: assessment, quarterly bills with balances, and payments received.
 */
final class EdmundsWippClient
{
    private const API = 'https://api.edmundsgovtech.cloud/wipp-core/v1';

    /** @return array{wipp_id: string, account: string} */
    public static function parse(string $url): array
    {
        $u = parse_url(trim($url));
        parse_str($u['query'] ?? '', $q);
        if (($u['scheme'] ?? '') !== 'https' || ($u['host'] ?? '') !== 'wipp.edmundsgovtech.cloud'
            || ! preg_match('#^/view/wippTaxes/(\d{1,12})/?$#', $u['path'] ?? '', $m) || ! preg_match('/^\d{1,8}$/', (string) ($q['wippId'] ?? ''))) {
            throw new ApiError('validation_failed', 'Paste the "View taxes" link from wipp.edmundsgovtech.cloud (…/view/wippTaxes/<account>?wippId=<town>).', 422, ['tax_portal_url' => ['unsupported link']]);
        }

        return ['wipp_id' => (string) $q['wippId'], 'account' => $m[1]];
    }

    /** @return array{info: array, bills: list<array>, payments: list<array>} */
    public function fetch(string $wippId, string $account, string $paymentsSince): array
    {
        $http = Http::timeout(20)->retry(1, 1000, throw: false)->acceptJson()->withHeaders([
            'x-wipp-id' => $wippId, 'Origin' => 'https://wipp.edmundsgovtech.cloud', 'Referer' => 'https://wipp.edmundsgovtech.cloud/',
            'User-Agent' => 'Mozilla/5.0 (compatible; McNuttLegacy/1.0; +https://legacy.mcnutt.cloud)',
        ]);
        $acct = rawurlencode($account);
        $taxes = $http->get(self::API."/wippTaxes/{$acct}");
        if ($taxes->status() === 404) {
            throw new ApiError('not_found', 'The tax portal has no account '.$account.'.', 404);
        }
        if (! $taxes->ok() || ! is_array($taxes->json('propertyInfo'))) {
            throw new ApiError('upstream_unavailable', 'The tax portal did not return the account (HTTP '.$taxes->status().').', 502);
        }
        $pay = $http->get(self::API."/billingAccounts/wippTaxes/{$acct}/payments", ['paymentsAfterDate' => $paymentsSince]);
        $info = (array) $taxes->json('propertyInfo');
        $bills = [];
        foreach ((array) $taxes->json('taxYears') as $year => $kinds) {
            foreach ((array) ($kinds['NJTAX'] ?? []) as $b) {
                for ($q = 1; $q <= 4; $q++) {
                    $billed = Dec::add(Dec::norm((string) ($b["qtr{$q}OrigBilled"] ?? '0')), Dec::norm((string) ($b["qtr{$q}AdjBilled"] ?? '0')));
                    if (Dec::cmp($billed, '0') <= 0) {
                        continue;
                    }
                    $due = (string) ($b["qtr{$q}DueDate"] ?? '');
                    $bills[] = ['year' => (int) $year, 'quarter' => $q, 'amount' => $billed, 'balance' => Dec::norm((string) ($b["qtr{$q}PrnBal"] ?? '0')),
                        'interest_due' => Dec::norm((string) ($b["qtr{$q}IntDue"] ?? '0')), 'due_on' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) && $due > '1900' ? $due : null];
                }
            }
        }
        $payments = [];
        foreach ($pay->ok() ? (array) $pay->json() : [] as $p) {
            if (isset($p['paymentDate'], $p['amt']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $p['paymentDate'])) {
                $payments[] = ['date' => (string) $p['paymentDate'], 'amount' => Dec::norm((string) $p['amt']), 'id' => (string) ($p['transactionId'] ?? '')];
            }
        }

        return [
            'info' => ['land' => $info['landValue'] ?? null, 'improvement' => $info['imprValue'] ?? null, 'total' => $info['netValue'] ?? null,
                'property_class' => trim((string) ($info['propertyClass'] ?? '')) ?: null, 'location' => trim((string) ($info['propertyLoc'] ?? '')) ?: null,
                'last_paid_on' => $info['lastDatePaid'] ?? null, 'tax_sale' => ($info['taxSaleFlag'] ?? 'N') === 'Y', 'per_diem' => $info['taxPerDiem'] ?? null],
            'bills' => $bills, 'payments' => $payments,
            'payments_available' => $pay->ok(),
        ];
    }
}
