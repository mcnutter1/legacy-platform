<?php

namespace App\Services;

use App\Services\Integrations\FinanceSyncService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Operating businesses (LLCs, corporations, partnerships, sole proprietorships) with their cash-basis books:
 * a yearly summary and Schedule C view per business, and a P&L by month and by year from business_ledger_lines.
 */
final class BusinessService
{
    public const KINDS = ['llc', 'corporation', 's_corp', 'c_corp', 'partnership', 'sole_prop'];

    private const SECTIONS = ['income' => 'Income', 'cogs' => 'Cost of goods sold', 'expense' => 'Expenses'];

    private ?Collection $conns = null;

    public function __construct(private readonly AccessContext $ctx) {}

    public static function isBusiness(?string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /** Every business entity plus any entity with books or a books connection, with the year's summary. Active first. */
    public function list(int $y): array
    {
        $ids = $this->ctx->canAny('ledger') ? $this->ctx->constrain(DB::table('business_ledger_lines'), 'ledger')->whereNull('archived_at')
            ->whereBetween('posted_on', ["{$y}-01-01", "{$y}-12-31"])->distinct()->pluck('entity_id') : collect();
        $ids = $ids->merge($this->connections()->map(fn ($c) => $this->config($c)['entity_id'] ?? null)->filter())->unique()->values();
        $entities = $this->ctx->canAny('governance') ? $this->ctx->constrain(DB::table('legal_entities'), 'governance')->whereNull('archived_at')
            ->where(fn ($q) => $q->whereIn('kind', self::KINDS)->orWhereIn('id', $ids))->get()->keyBy('id') : collect();
        foreach ($ids as $id) {
            $entities[$id] ??= (object) ['id' => $id, 'name' => 'Business', 'kind' => null, 'tax_classification' => null, 'status' => null, 'jurisdiction' => null, 'formed_on' => null];
        }

        return $entities->values()->map(fn ($e) => $this->summary($e, $y))
            ->sortBy(fn ($b) => [$b['status'] === 'dissolved' ? 1 : 0, strtolower($b['name'])])->values()->all();
    }

    /** One business: the year's summary and Schedule C view plus its P&L. */
    public function show(string $id, int $y): array
    {
        if (! $this->ctx->canAny('governance')) {
            throw ApiError::notFound();
        }
        $e = $this->ctx->constrain(DB::table('legal_entities'), 'governance')->whereNull('archived_at')->where('id', $id)->first() ?? throw ApiError::notFound();

        return $this->summary($e, $y) + ['pnl' => $this->pnl($id, $y)];
    }

    private function summary(object $e, int $y): array
    {
        $lines = $this->ctx->canAny('ledger');
        $totals = $lines ? $this->totals($e->id, "{$y}-01-01", "{$y}-12-31") : collect();
        $sc = FinanceSyncService::scheduleC($totals, FinanceSyncService::accountMaps($totals->pluck('connection_id')));
        $prior = $lines ? FinanceSyncService::scheduleC($this->totals($e->id, ($y - 1).'-01-01', ($y - 1).'-12-31'), [])['book'] : null;
        $conn = $this->connections()->first(fn ($c) => ($this->config($c)['entity_id'] ?? null) === $e->id);
        $filing = $this->ctx->canAny('governance') ? $this->ctx->constrain(DB::table('legal_obligations'), 'governance')->whereNull('archived_at')
            ->where('entity_id', $e->id)->whereIn('status', ['open', 'prepared', 'extended'])->orderBy('due_on')->first() : null;

        return ['entity_id' => $e->id, 'name' => $e->name, 'kind' => $e->kind, 'tax_classification' => $e->tax_classification, 'status' => $e->status,
            'jurisdiction' => $e->jurisdiction, 'formed_on' => $e->formed_on,
            'owners' => DB::table('ownership_interests')->where('subject_type', 'entity')->where('subject_id', $e->id)->whereNull('archived_at')->count(),
            'lines' => (int) $totals->sum('n'),
            'book' => array_map(fn ($v) => Dec::round($v, 2), $sc['book']),
            'prior_book' => $prior && Dec::cmp(Dec::add(...array_values(array_map(fn ($v) => Dec::abs($v), $prior))), '0') !== 0 ? array_map(fn ($v) => Dec::round($v, 2), $prior) : null,
            'schedule_c' => ['gross' => Dec::round($sc['gross'], 2), 'returns' => Dec::round($sc['returns'], 2), 'cogs' => Dec::round($sc['cogs'], 2),
                'expenses' => array_map(fn ($v) => Dec::round($v, 2), $sc['expenses']), 'net' => Dec::round($sc['net'], 2),
                'meals_nondeductible' => Dec::round($sc['meals_nondeductible'], 2), 'excluded' => Dec::round($sc['excluded'], 2), 'unmapped' => $sc['unmapped']],
            'next_filing' => $filing ? ['title' => $filing->title, 'due_on' => $filing->due_on, 'overdue' => $filing->due_on < now()->toDateString()] : null,
            'connection' => $conn ? ['id' => $conn->id, 'label' => $conn->label, 'status' => $conn->status, 'last_success_at' => $conn->last_success_at,
                'tax_estimate' => (json_decode((string) $conn->last_sync_stats, true) ?: [])['tax_estimate'] ?? null] : null];
    }

    /**
     * Cash-basis P&L for the year by month and account, with the same period of the prior year, and every year of books by account.
     * Sections are income, cost of goods sold and expenses; balance-sheet and equity lines (draws, transfers) never appear.
     */
    public function pnl(string $id, int $y): array
    {
        $empty = ['year' => $y, 'years' => [], 'as_of' => null, 'months' => [], 'monthly' => null, 'annual' => null];
        if (! $this->ctx->canAny('ledger')) {
            return $empty;
        }
        $base = fn () => $this->ctx->constrain(DB::table('business_ledger_lines'), 'ledger')->where('entity_id', $id)->whereNull('archived_at')->whereIn('account_type', array_keys(self::SECTIONS));
        $years = $base()->selectRaw('SUBSTR(posted_on, 1, 4) as yr')->distinct()->pluck('yr')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $asOf = $base()->whereBetween('posted_on', ["{$y}-01-01", "{$y}-12-31"])->max('posted_on');
        $cutoff = $y === (int) now()->year && $asOf ? substr((string) $asOf, 5, 5) : '12-31';
        $months = array_map(fn ($m) => sprintf('%d-%02d', $y, $m), range(1, 12));
        $group = fn ($q, ?string $col) => $q->selectRaw('connection_id, account_ref, account_type, MAX(account_name) as name, MAX(account_code) as code, SUM(amount) as total'.($col ? ", {$col} as col" : ''))
            ->groupBy(...array_filter(['connection_id', 'account_ref', 'account_type', $col ? 'col' : null]))->get();
        $monthly = $group($base()->whereBetween('posted_on', ["{$y}-01-01", "{$y}-12-31"]), 'SUBSTR(posted_on, 1, 7)');
        $prior = $group($base()->whereBetween('posted_on', [($y - 1).'-01-01', ($y - 1).'-'.$cutoff]), null)->each(fn ($r) => $r->col = 'prior');
        $annual = $group($base(), 'SUBSTR(posted_on, 1, 4)');

        $keyed = fn (Collection $rows) => $rows->each(fn ($r) => $r->key = $r->connection_id.'|'.$r->account_ref);

        return ['year' => $y, 'years' => $years, 'as_of' => $asOf, 'prior_through' => ($y - 1).'-'.$cutoff, 'months' => $months,
            'monthly' => self::grid($keyed($monthly->concat($prior)), $months, true), 'annual' => self::grid($keyed($annual), array_map('strval', $years), false)];
    }

    /**
     * Accounts × columns grouped into income / COGS / expense sections, with gross profit and net rows.
     * Rows: {account_type, key, name, code, col (a column, or 'prior'), total}.
     */
    public static function grid(Collection $rows, array $cols, bool $withPrior, array $labels = self::SECTIONS): array
    {
        $zero = fn () => array_fill_keys($cols, '0');
        $sections = [];
        foreach (self::SECTIONS as $type => $default) {
            $accts = [];
            foreach ($rows->where('account_type', $type) as $r) {
                $k = $r->key;
                $accts[$k] ??= ['key' => $k, 'name' => $r->name ?: 'Uncategorized', 'code' => $r->code, 'values' => $zero(), 'prior' => '0'];
                $amt = Dec::norm((string) $r->total);
                if ($r->col === 'prior') {
                    $accts[$k]['prior'] = Dec::add($accts[$k]['prior'], $amt);
                } elseif (isset($accts[$k]['values'][$r->col])) {
                    $accts[$k]['values'][$r->col] = Dec::add($accts[$k]['values'][$r->col], $amt);
                }
            }
            uasort($accts, fn ($a, $b) => [(string) $a['code'], $a['name']] <=> [(string) $b['code'], $b['name']]);
            $sections[$type] = ['type' => $type, 'label' => $labels[$type] ?? $default, 'accounts' => array_values($accts), 'row' => self::sum($accts, $cols)];
        }
        $gross = self::combine($sections['income']['row'], $sections['cogs']['row'], $cols);
        $net = self::combine($gross, $sections['expense']['row'], $cols);
        $fmt = function (array $row) use ($cols, $withPrior) {
            $out = ['values' => array_values(array_map(fn ($v) => Dec::round($v, 2), array_intersect_key($row['values'], array_flip($cols)))), 'total' => Dec::round($row['total'], 2)];

            return $withPrior ? $out + ['prior' => Dec::round($row['prior'], 2)] : $out;
        };

        return ['sections' => array_values(array_map(fn ($s) => ['type' => $s['type'], 'label' => $s['label'],
            'accounts' => array_map(fn ($a) => ['key' => $a['key'], 'name' => $a['name'], 'code' => $a['code']] + $fmt(self::sum([$a], $cols)), $s['accounts'])] + $fmt($s['row']), $sections)),
            'gross_profit' => $fmt($gross), 'net' => $fmt($net)];
    }

    private static function sum(array $accts, array $cols): array
    {
        $row = ['values' => array_fill_keys($cols, '0'), 'prior' => '0'];
        foreach ($accts as $a) {
            foreach ($cols as $c) {
                $row['values'][$c] = Dec::add($row['values'][$c], $a['values'][$c]);
            }
            $row['prior'] = Dec::add($row['prior'], $a['prior']);
        }
        $row['total'] = Dec::add('0', ...array_values($row['values']));

        return $row;
    }

    private static function combine(array $a, array $b, array $cols): array
    {
        $row = ['values' => [], 'prior' => Dec::sub($a['prior'], $b['prior']), 'total' => Dec::sub($a['total'], $b['total'])];
        foreach ($cols as $c) {
            $row['values'][$c] = Dec::sub($a['values'][$c], $b['values'][$c]);
        }

        return $row;
    }

    private function totals(string $entityId, string $from, string $to): Collection
    {
        return $this->ctx->constrain(DB::table('business_ledger_lines'), 'ledger')->where('entity_id', $entityId)->whereNull('archived_at')
            ->whereBetween('posted_on', [$from, $to])->selectRaw('connection_id, account_ref, account_type, SUM(amount) as total, COUNT(*) as n')
            ->groupBy('connection_id', 'account_ref', 'account_type')->get();
    }

    private function connections(): Collection
    {
        return $this->conns ??= $this->ctx->canAny('ledger')
            ? $this->ctx->constrain(DB::table('source_connections'), 'ledger')->whereNull('archived_at')->where('provider', 'invoices')->get()
            : collect();
    }

    private function config(object $c): array
    {
        return json_decode((string) $c->config, true) ?: [];
    }
}
