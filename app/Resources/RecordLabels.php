<?php

namespace App\Resources;

use App\Support\AccessContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Human-readable labels for records shown in pickers and reference cells: `_title` (what it is) and `_subtitle`
 * (enough detail to tell similar records apart). Rows passed in are already authorized; parent records used in a
 * label (a tranche's grant, a paycheck's employer…) are read through `constrain()`, so hidden parents are left out.
 * Sensitive fields are never used.
 */
final class RecordLabels
{
    private const ACRONYMS = ['rsu' => 'RSU', 'psu' => 'PSU', 'iso' => 'ISO', 'nso' => 'NSO', 'rsa' => 'RSA', 'espp' => 'ESPP', 'sar' => 'SAR', 'miu' => 'MIU', 'llc' => 'LLC',
        'ira' => 'IRA', 'hsa' => 'HSA', 'fsa' => 'FSA', 'cd' => 'CD', 'etf' => 'ETF', 'reit' => 'REIT', 'heloc' => 'HELOC', 'cpa' => 'CPA', 'w2' => 'W-2', 'poa' => 'POA', 'ltr' => 'LTR',
        'str' => 'STR', 'mfj' => 'MFJ', 'mfs' => 'MFS', 'hoh' => 'HOH', 'qss' => 'QSS', '401k' => '401(k)', '403b' => '403(b)', '457b' => '457(b)', '529' => '529', 'k1' => 'K-1', 'nj' => 'NJ'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** @param list<array<string, mixed>> $records presented records of one type @return list<array<string, mixed>> */
    public function attach(string $type, array $records): array
    {
        $def = Registry::get($type);
        $ids = array_values(array_filter(array_column($records, 'id')));
        if (! $def || ! $ids) {
            return $records;
        }
        $sensitive = array_keys($def['sensitive'] ?? []);
        $rows = DB::table($def['table'] ?? $type)->whereIn('id', $ids)->get()->keyBy('id')
            ->map(fn ($r) => new LabelRow(array_diff_key((array) $r, array_flip($sensitive))));
        $parents = $this->parents($def, $rows->values()->all());
        foreach ($records as &$rec) {
            $row = $rows[$rec['id'] ?? ''] ?? null;
            if (! $row) {
                continue;
            }
            try {
                [$title, $subtitle] = $this->describe($type, $row, $parents) + [null, null];
            } catch (\Throwable $e) {
                // A label is cosmetic: never fail the request over it.
                report($e);
                [$title, $subtitle] = [null, null];
            }
            $rec['_title'] = ($rec['_title'] ?? null) ?: ($title ?: null);
            $rec['_subtitle'] = $subtitle ?: null;
        }

        return $records;
    }

    /** Visible parent records referenced by these rows, keyed "type:id" → row. */
    private function parents(array $def, array $rows): array
    {
        $want = [];
        foreach ($def['fields'] as $name => $spec) {
            $f = Registry::field($spec);
            if ($f['type'] === 'ref' && $f['ref'] && $f['ref'] !== 'documents') {
                foreach ($rows as $r) {
                    if (! empty($r->{$name})) {
                        $want[$f['ref']][$r->{$name}] = true;
                    }
                }
            }
        }
        $out = [];
        foreach ($want as $type => $ids) {
            $pdef = Registry::get($type);
            if (! $pdef || ! $this->ctx->canAny($pdef['domain'])) {
                continue;
            }
            $sensitive = array_flip(array_keys($pdef['sensitive'] ?? []));
            // Workspace-wide tables (e.g. instruments) have no scope column; the domain check above is their access rule.
            $q = ($pdef['unscoped'] ?? false)
                ? DB::table($pdef['table'] ?? $type)->where('workspace_id', $this->ctx->workspace->id)
                : $this->ctx->constrain(DB::table($pdef['table'] ?? $type), $pdef['domain'], 'read', $pdef['year'] ?? null);
            $q->whereIn('id', array_keys($ids))->whereNull('archived_at');
            foreach ($q->get() as $p) {
                $out["{$type}:{$p->id}"] = new LabelRow(array_diff_key((array) $p, $sensitive));
            }
        }

        return $out;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function describe(string $type, object $r, array $p): array
    {
        $parent = fn (string $t, ?string $id) => $id ? ($p["{$t}:{$id}"] ?? null) : null;
        $grantName = fn (?object $g) => $g ? trim($g->company_name.' '.self::e($g->grant_type)) : null;
        $join = fn (array $parts) => implode(' · ', array_values(array_filter($parts, fn ($x) => $x !== null && $x !== '')));

        return match ($type) {
            'equity_tranches' => (function () use ($r, $parent, $grantName, $join) {
                $g = $parent('equity_grants', $r->grant_id);

                return [$join([$grantName($g) ?? 'Grant', 'vests '.self::d($r->vest_date)]),
                    $join([self::q($r->units).' units', self::e($r->condition), self::e($r->status), $g ? 'granted '.self::d($g->grant_date) : null,
                        $r->strike_price ? 'strike '.self::m($r->strike_price, 2) : null])];
            })(),
            'equity_grants' => [$join([$r->company_name, self::e($r->grant_type)]),
                $join(['granted '.self::d($r->grant_date), self::q($r->units).' units', $r->strike_price ? 'strike '.self::m($r->strike_price, 2) : null, $r->grant_ref, self::e($r->status)])],
            'equity_events' => (function () use ($r, $parent, $grantName, $join) {
                return [$join([self::e($r->kind), self::d($r->event_date)]), $join([$grantName($parent('equity_grants', $r->grant_id)), self::q($r->units).' units', $r->fmv ? 'FMV '.self::m($r->fmv, 2) : null])];
            })(),
            'payroll_snapshots' => (function () use ($r, $parent, $join) {
                $e = $parent('employments', $r->employment_id);

                return [$join([($e->employer_name ?? 'Paycheck'), self::d($r->pay_date)]),
                    $join([self::e($r->run_kind), 'gross '.self::m($r->gross), 'net '.self::m($r->net), $r->period_start ? self::d($r->period_start).'–'.self::d($r->period_end) : null,
                        self::e($r->status), $parent('persons', $r->person_id)->display_name ?? null])];
            })(),
            'employments' => [$join([$r->employer_name, $r->title]),
                $join([$parent('persons', $r->person_id)->display_name ?? null, self::e($r->kind), ($r->start_on ? self::d($r->start_on) : '?').' – '.($r->end_on ? self::d($r->end_on) : 'present')])],
            'lots' => (function () use ($r, $parent, $join) {
                $i = $parent('instruments', $r->instrument_id);

                return [$join([($i->symbol ?? 'Lot'), 'acquired '.self::d($r->acquired_on)]),
                    $join([self::q($r->remaining_quantity).' of '.self::q($r->quantity).' shares', 'basis '.self::m($r->cost_basis), self::e($r->origin), $parent('accounts', $r->account_id)->name ?? null])];
            })(),
            'holdings' => (function () use ($r, $parent, $join) {
                $i = $parent('instruments', $r->instrument_id);

                return [$join([$i->symbol ?? 'Holding', $parent('accounts', $r->account_id)->name ?? null]),
                    $join([self::q($r->quantity).' shares', $r->market_value ? self::m($r->market_value) : null, 'as of '.self::d($r->as_of)])];
            })(),
            'transactions' => [$r->description ?: ($r->merchant ?: self::e($r->kind)),
                $join([self::d($r->posted_on), self::m($r->amount, 2), $parent('accounts', $r->account_id)->name ?? null, $r->category])],
            'property_improvements' => [$r->description,
                $join([$parent('properties', $r->property_id)->name ?? null, $r->project, 'in service '.self::d($r->placed_in_service_on), self::m($r->cost)])],
            'home_systems' => [$r->name, $join([self::e($r->kind), trim(($r->manufacturer ?? '').' '.($r->model ?? '')) ?: null, $r->location,
                $r->installed_on ? 'installed '.self::d($r->installed_on) : null, $parent('properties', $r->property_id)->name ?? null, $r->status !== 'in_service' ? self::e($r->status) : null])],
            'home_system_warranties' => [$join([$r->provider, self::e($r->coverage ?? $r->kind)]),
                $join([$parent('home_systems', $r->system_id)->name ?? null, self::d($r->starts_on).' – '.($r->ends_on ? self::d($r->ends_on) : 'lifetime')])],
            'insurance_claims' => [$join([$r->description, self::d($r->loss_date)]), $join([$parent('insurance_policies', $r->policy_id)->name ?? null, self::e($r->stage ?? $r->status)])],
            'claim_quotes' => [$join([$r->contractor, $r->total !== null ? self::m($r->total) : null]), $join([self::e($r->trade), $r->quoted_on ? self::d($r->quoted_on) : null, self::e($r->status)])],
            'claim_items' => [$join([$r->description, self::m($r->claimed_amount)]), $join([self::e($r->category), self::e($r->decision)])],
            'claim_payments' => [$join([self::e($r->kind), self::m($r->amount)]), $join([self::d($r->paid_on), $r->payer])],
            'home_system_services' => [$join([$r->summary, self::d($r->service_on)]), $join([$parent('home_systems', $r->system_id)->name ?? null, self::e($r->kind), $r->cost !== null ? self::m($r->cost) : null])],
            'tax_documents' => [$join([(string) $r->tax_year, $r->form, $r->payer]),
                $join([$parent('persons', $r->person_id)->display_name ?? null, self::e($r->status), $r->corrected ? 'corrected' : null])],
            'tax_runs' => [$join([(string) $r->tax_year, self::e($r->kind), self::e($r->scenario)]), $join([self::e($r->status), 'run '.self::d($r->created_at)])],
            'instruments' => [$r->symbol, $join([$r->name, self::e($r->kind)])],
            'insurance_policies' => [$r->name, $join([self::e($r->kind), $r->carrier, self::e($r->status), $r->term_end ? 'term ends '.self::d($r->term_end) : null])],
            'liabilities' => [$r->name, $join([self::e($r->kind), $r->lender, $r->current_balance !== null ? 'balance '.self::m($r->current_balance) : null, self::e($r->status)])],
            'accounts' => [$r->name, $join([$r->institution, self::e($r->kind), isset($r->mask) && $r->mask ? '••'.$r->mask : null, $r->status !== 'open' ? self::e($r->status) : null])],
            'documents' => [$r->title, $join([self::e($r->doc_type), $r->tax_year ? (string) $r->tax_year : null, 'added '.self::d($r->created_at)])],
            'legal_entities' => [$r->name, $join([self::e($r->kind), $r->jurisdiction, self::e($r->status)])],
            'tax_units' => [$r->name, $join([(string) $r->tax_year, self::e($r->filing_status), $r->state !== 'NONE' ? $r->state : null])],
            'contacts' => [$r->name, $join([self::e($r->kind), $r->organization])],
            'estate_documents' => [$r->title, $join([self::e($r->kind), $parent('persons', $r->person_id)->display_name ?? null, $r->executed_on ? 'executed '.self::d($r->executed_on) : null, self::e($r->status)])],
            'plans' => [$r->name, $join([self::e($r->kind), $r->start_year.'–'.$r->horizon_year, self::e($r->status)])],
            'plan_scenarios' => [$r->name, $join([$parent('plans', $r->plan_id)->name ?? null, $r->is_baseline ? 'baseline' : null, self::e($r->status)])],
            'properties' => [$r->name, $join([self::e($r->kind), implode(', ', array_filter([$r->address_line, $r->city, $r->state])) ?: null, self::e($r->status)])],
            'assets' => [$r->name, $join([self::e($r->kind), trim(implode(' ', array_filter([$r->model_year, $r->make, $r->model]))) ?: null, self::e($r->status)])],
            'insurance_shopping_cases' => [$r->name, $join([self::e($r->need), $parent('insurance_policies', $r->policy_id)->name ?? null, self::e($r->status)])],
            'policy_coverages' => [$r->coverage, $join([$parent('insurance_policies', $r->policy_id)->name ?? null, $r->limit_amount ? 'limit '.self::m($r->limit_amount) : $r->limit_text,
                $r->deductible ? 'deductible '.self::m($r->deductible) : null])],
            'estate_scenarios' => [$r->name, 'assumes '.$r->assumed_year],
            'source_connections' => [$r->label, $join([self::e($r->provider), self::e($r->status)])],
            'households' => [$r->name, implode(', ', array_filter([$r->city, $r->state])) ?: null],
            'persons' => [$r->display_name, $r->birth_date ? 'born '.substr((string) $r->birth_date, 0, 4) : null],
            default => [null, null],
        };
    }

    private static function d(mixed $v): ?string
    {
        return $v ? Carbon::parse((string) $v)->format('M j, Y') : null;
    }

    private static function m(mixed $v, int $decimals = 0): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $n = (float) $v;

        return ($n < 0 ? '−$' : '$').number_format(abs($n), $decimals);
    }

    private static function q(mixed $v): string
    {
        $s = number_format((float) $v, 4);

        return rtrim(rtrim($s, '0'), '.');
    }

    public static function e(?string $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return self::ACRONYMS[$v] ?? ucfirst(implode(' ', array_map(fn ($w) => self::ACRONYMS[$w] ?? $w, explode('_', $v))));
    }
}
