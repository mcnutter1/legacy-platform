<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loan payments read from bank transactions (committed, or staged from Monarch and not yet committed): each outflow
 * categorized as a mortgage or loan payment is matched to a debt by payee, lender name or amount, recorded as a
 * liability payment, and used to learn the day the loan is usually paid. Recurring loan payments that match no debt
 * are reported so the debt can be added.
 */
final class LoanPayments
{
    private const CATEGORY = '/mortgage|loan|heloc|auto payment|student/i';

    private const STOP = ['bank', 'of', 'the', 'and', 'mortgage', 'mortgages', 'servicing', 'services', 'service', 'corporation', 'corp', 'company', 'co', 'savings',
        'loan', 'loans', 'association', 'assn', 'inc', 'llc', 'na', 'fsb', 'financial', 'finance', 'federal', 'credit', 'union', 'cu', 'home', 'lending'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** Match the last $days of loan payments to debts and record them. */
    public function sync(int $days = 400): array
    {
        $stats = ['payments_created' => 0, 'debts_matched' => 0, 'payment_days_set' => 0];
        if (! $this->ctx->canAny('debt') || ! $this->ctx->canAny('ledger')) {
            return $stats + ['unmatched' => []];
        }
        $loans = $this->ctx->constrain(DB::table('liabilities'), 'debt', 'write')->whereNull('archived_at')->where('status', 'active')->get();
        $cands = $this->candidates(now()->subDays($days)->toDateString());
        $taken = [];
        foreach ($loans as $l) {
            $mine = $cands->filter(fn ($t) => ! isset($taken[$t['ref']]) && $t['account_id'] !== $l->account_id && $this->matches($l, $t))->values();
            if ($mine->isEmpty()) {
                continue;
            }
            $stats['debts_matched']++;
            $seen = DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')->get(['id', 'paid_on', 'total', 'source_ref'])
                ->map(fn ($p) => ['id' => $p->id, 'ref' => $p->source_ref, 'on' => substr((string) $p->paid_on, 0, 10), 'amount' => Dec::norm((string) $p->total)])->all();
            foreach ($mine as $t) {
                $taken[$t['ref']] = true;
                if (DB::table('liability_payments')->where('liability_id', $l->id)->where('source_ref', $t['ref'])->exists()) {
                    continue;
                }
                // Already recorded (from a statement, or re-issued pending → posted under a new id) within a few days: link it, don't add it.
                $dup = collect($seen)->first(fn ($p) => Dec::cmp($p['amount'], $t['amount']) === 0 && abs(strtotime($p['on']) - strtotime($t['posted_on'])) <= 3 * 86400);
                if ($dup) {
                    if (! $dup['ref'] && $dup['id']) {
                        DB::table('liability_payments')->where('id', $dup['id'])->update(['source_ref' => $t['ref'], 'transaction_id' => $t['transaction_id'], 'updated_at' => now()]);
                    }
                    continue;
                }
                $seen[] = ['id' => null, 'ref' => $t['ref'], 'on' => $t['posted_on'], 'amount' => $t['amount']];
                DB::table('liability_payments')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $l->workspace_id, 'scope_id' => $l->scope_id, 'liability_id' => $l->id,
                    'paid_on' => $t['posted_on'], 'total' => $t['amount'], 'transaction_id' => $t['transaction_id'], 'source' => 'bank_transaction', 'source_ref' => $t['ref'],
                    'value_state' => 'actual', 'edit_version' => 1, 'created_by' => $this->ctx->user->id, 'updated_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                $stats['payments_created']++;
            }
            $set = [];
            if (! $l->payee) {
                $set['payee'] = mb_substr($mine->countBy('merchant')->sortDesc()->keys()->first(), 0, 120);
            }
            if (! $l->payment_day) {
                $set['payment_day'] = self::usualDay($mine->pluck('posted_on')->all());
                $stats['payment_days_set']++;
            }
            if ($set) {
                DB::table('liabilities')->where('id', $l->id)->update($set + ['updated_at' => now()]);
            }
        }
        $stats['unmatched'] = $this->recurring($cands->reject(fn ($t) => isset($taken[$t['ref']])));

        return $stats;
    }

    /** Recurring loan payments (two or more months) that no debt claims. */
    public function unmatched(int $days = 120): array
    {
        if (! $this->ctx->canAny('debt') || ! $this->ctx->canAny('ledger')) {
            return [];
        }
        $claimed = DB::table('liability_payments')->where('workspace_id', $this->ctx->workspace->id)->whereNull('archived_at')->whereNotNull('source_ref')->pluck('source_ref')->flip();
        $own = $this->ctx->constrain(DB::table('liabilities'), 'debt')->whereNull('archived_at')->whereNotNull('account_id')->pluck('account_id')->flip();

        return $this->recurring($this->candidates(now()->subDays($days)->toDateString())->reject(fn ($t) => isset($claimed[$t['ref']]) || isset($own[$t['account_id']])));
    }

    /** Median day of month the payments post on. */
    public static function usualDay(array $dates): int
    {
        $d = array_map(fn ($x) => (int) substr((string) $x, 8, 2), $dates);
        sort($d);

        return $d[intdiv(count($d) - 1, 2)];
    }

    private function recurring(Collection $rest): array
    {
        return $rest->groupBy(fn ($t) => self::norm($t['merchant']))->filter(fn ($g) => $g->pluck('posted_on')->map(fn ($d) => substr($d, 0, 7))->unique()->count() >= 2)
            ->map(fn ($g) => ['payee' => $g->first()['merchant'], 'payments' => $g->count(), 'last_paid_on' => $g->max('posted_on'),
                'typical' => Dec::round($g->sortByDesc('posted_on')->first()['amount'], 2), 'day' => self::usualDay($g->pluck('posted_on')->all())])
            ->sortByDesc('typical')->values()->all();
    }

    private function matches(object $l, array $t): bool
    {
        $m = self::norm($t['merchant']);
        if ($l->payee) {
            return $m !== '' && (str_contains($m, self::norm($l->payee)) || str_contains(self::norm($l->payee), $m));
        }
        $lt = self::tokens((string) $l->lender);
        $mt = self::tokens($t['merchant']);
        foreach ($lt as $a) {
            foreach ($mt as $b) {
                if ($a === $b || (strlen($a) >= 3 && strlen($b) >= 3 && substr($a, 0, 2) === substr($b, 0, 2) && (str_starts_with($a, $b) || str_starts_with($b, $a) || levenshtein($a, substr($b, 0, strlen($a))) <= 1))) {
                    return true;
                }
            }
        }
        // A servicer change renames the payee; an exact scheduled amount still identifies the loan.
        foreach ([$l->payment_amount, $l->payment_amount !== null && $l->escrow_amount !== null ? Dec::add(Dec::norm($l->payment_amount), Dec::norm($l->escrow_amount)) : null] as $amt) {
            if ($amt !== null && Dec::cmp(Dec::abs(Dec::sub(Dec::norm($amt), $t['amount'])), '1') <= 0) {
                return true;
            }
        }

        return false;
    }

    /** Loan-category outflows: committed transactions plus staged Monarch rows not yet committed (latest copy per transaction). */
    private function candidates(string $since): Collection
    {
        $out = [];
        foreach ($this->ctx->constrain(DB::table('transactions'), 'ledger')->whereNull('archived_at')->whereNull('superseded_by_id')->where('posted_on', '>=', $since)
            ->where('amount', '<', 0)->get(['id', 'account_id', 'posted_on', 'amount', 'merchant', 'description', 'category', 'external_id']) as $t) {
            if (preg_match(self::CATEGORY, (string) $t->category)) {
                $ref = $t->external_id ?: "transaction:{$t->id}";
                $out[$ref] = ['ref' => $ref, 'transaction_id' => $t->id, 'account_id' => $t->account_id, 'posted_on' => substr((string) $t->posted_on, 0, 10),
                    'amount' => Dec::abs(Dec::norm((string) $t->amount)), 'merchant' => (string) ($t->merchant ?: $t->description), 'category' => $t->category];
            }
        }
        $batches = $this->ctx->constrain(DB::table('import_batches'), 'ledger')->whereNull('archived_at')->whereNull('reversed_at')->whereNotNull('connection_id')->pluck('id');
        foreach (DB::table('import_rows')->whereIn('batch_id', $batches)->whereNotNull('external_id')->whereNull('transaction_id')->orderBy('created_at')->get(['external_id', 'normalized']) as $r) {
            $n = json_decode((string) $r->normalized, true) ?: [];
            if (isset($out[$r->external_id]) && $out[$r->external_id]['transaction_id'] || ($n['posted_on'] ?? '') < $since || ! preg_match(self::CATEGORY, (string) ($n['category'] ?? ''))
                || ! isset($n['amount']) || Dec::cmp(Dec::norm($n['amount']), '0') >= 0) {
                continue;
            }
            $out[$r->external_id] = ['ref' => $r->external_id, 'transaction_id' => null, 'account_id' => $n['account_id'] ?? null, 'posted_on' => $n['posted_on'],
                'amount' => Dec::abs(Dec::norm($n['amount'])), 'merchant' => (string) ($n['merchant'] ?? $n['description'] ?? ''), 'category' => $n['category']];
        }

        return collect(array_values($out))->sortBy('posted_on')->values();
    }

    private static function norm(?string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $s));
    }

    private static function tokens(string $s): array
    {
        return array_values(array_diff(preg_split('/[^a-z0-9]+/', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY), self::STOP));
    }
}
