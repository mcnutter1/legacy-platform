<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Outflows from bank data: committed transactions plus staged Monarch rows not yet committed (latest copy per transaction). */
final class BankOutflows
{
    /**
     * @param  callable(string $category, string $merchant): bool  $keep
     * @return Collection<int, array{ref:string, transaction_id:?string, account_id:?string, posted_on:string, amount:string, merchant:string, category:?string}>
     */
    public static function list(AccessContext $ctx, string $since, callable $keep): Collection
    {
        $out = [];
        foreach ($ctx->constrain(DB::table('transactions'), 'ledger')->whereNull('archived_at')->whereNull('superseded_by_id')->where('posted_on', '>=', $since)
            ->where('amount', '<', 0)->get(['id', 'account_id', 'posted_on', 'amount', 'merchant', 'description', 'category', 'external_id']) as $t) {
            $merchant = (string) ($t->merchant ?: $t->description);
            if ($keep((string) $t->category, $merchant)) {
                $ref = $t->external_id ?: "transaction:{$t->id}";
                $out[$ref] = ['ref' => $ref, 'transaction_id' => $t->id, 'account_id' => $t->account_id, 'posted_on' => substr((string) $t->posted_on, 0, 10),
                    'amount' => Dec::abs(Dec::norm((string) $t->amount)), 'merchant' => $merchant, 'category' => $t->category];
            }
        }
        $batches = $ctx->constrain(DB::table('import_batches'), 'ledger')->whereNull('archived_at')->whereNull('reversed_at')->whereNotNull('connection_id')->pluck('id');
        foreach (DB::table('import_rows')->whereIn('batch_id', $batches)->whereNotNull('external_id')->whereNull('transaction_id')->orderBy('created_at')->get(['external_id', 'normalized']) as $r) {
            $n = json_decode((string) $r->normalized, true) ?: [];
            $merchant = (string) ($n['merchant'] ?? $n['description'] ?? '');
            if (isset($out[$r->external_id]) && $out[$r->external_id]['transaction_id'] || ($n['posted_on'] ?? '') < $since || ! $keep((string) ($n['category'] ?? ''), $merchant)
                || ! isset($n['amount']) || Dec::cmp(Dec::norm($n['amount']), '0') >= 0) {
                continue;
            }
            $out[$r->external_id] = ['ref' => $r->external_id, 'transaction_id' => null, 'account_id' => $n['account_id'] ?? null, 'posted_on' => $n['posted_on'],
                'amount' => Dec::abs(Dec::norm($n['amount'])), 'merchant' => $merchant, 'category' => $n['category'] ?? null];
        }

        return collect(array_values($out))->sortBy('posted_on')->values();
    }
}
