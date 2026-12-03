<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/** Overview rows and totals for the Real estate, Assets and Debts pages: value, cost, secured debt and equity per record. */
final class HoldingsOverviewService
{
    private const MONTHLY = ['monthly' => '1', 'biweekly' => '2.1666666667', 'quarterly' => '0.3333333333', 'annual' => '0.0833333333'];

    public function __construct(private readonly AccessContext $ctx) {}

    public function build(string $type): array
    {
        return $type === 'liability' ? $this->debts() : $this->owned($type);
    }

    private function owned(string $type): array
    {
        [$table, $domain, $costField] = $type === 'property' ? ['properties', 'real_estate', 'purchase_price'] : ['assets', 'assets', 'cost'];
        if (! $this->ctx->canAny($domain)) {
            throw ApiError::forbidden();
        }
        $today = now()->toDateString();
        $records = $this->ctx->constrain(DB::table($table), $domain, 'read')->whereNull('archived_at')->orderBy('name')->get();
        $canDebt = $this->ctx->canAny('debt');
        $loans = $canDebt ? $this->ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->where('status', 'active')
            ->where('collateral_type', $type)->whereIn('collateral_id', $records->pluck('id'))->orderBy('name')->get()->groupBy('collateral_id') : collect();
        $nw = new NetWorthService;
        $taxes = $type === 'property' ? DB::table('property_tax_years')->whereIn('property_id', $records->pluck('id'))->whereNull('archived_at')->whereNotNull('tax_amount')
            ->orderByDesc('tax_year')->get(['property_id', 'tax_amount'])->unique('property_id')->pluck('tax_amount', 'property_id') : collect();
        // Where assets are kept (only homes the caller can see are named).
        $homes = $type === 'asset' && $this->ctx->canAny('real_estate')
            ? $this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereIn('id', $records->pluck('stored_at_property_id')->filter()->unique())->pluck('name', 'id') : collect();
        $rows = [];
        foreach ($records as $r) {
            [$value, $method, $asOf] = $nw->valuation($type, $r->id, $today);
            $cost = $r->{$costField} !== null ? Dec::norm($r->{$costField}) : null;
            $atCost = false;
            if ($value === null && $cost !== null) {
                [$value, $method, $asOf, $atCost] = [$cost, 'cost', $r->acquired_on, true];
            }
            $ls = $loans[$r->id] ?? collect();
            $debt = $canDebt ? $ls->reduce(fn ($c, $l) => Dec::add($c, Dec::norm($l->current_balance ?? '0')), '0') : null;
            $row = ['id' => $r->id, 'name' => $r->name, 'kind' => $r->kind, 'status' => $r->status, 'acquired_on' => $r->acquired_on,
                'value' => $value, 'value_method' => $method, 'value_as_of' => $asOf, 'at_cost' => $atCost, 'cost' => $cost,
                'gain' => $value !== null && $cost !== null && ! $atCost ? Dec::sub($value, $cost) : null,
                'debt' => $debt, 'equity' => $value !== null && $debt !== null ? Dec::sub($value, $debt) : null,
                'ltv' => $value !== null && $debt !== null && Dec::cmp($value, '0') > 0 && Dec::cmp($debt, '0') > 0 ? Dec::round(Dec::div($debt, $value, 8), 4) : null,
                'loans' => $ls->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'balance' => $l->current_balance !== null ? Dec::norm($l->current_balance) : null, 'rate' => $l->interest_rate])->values()];
            $row += $type === 'property'
                ? ['city' => $r->city, 'state' => $r->state, 'annual_property_tax' => $r->annual_property_tax !== null ? Dec::norm($r->annual_property_tax) : (isset($taxes[$r->id]) ? Dec::norm($taxes[$r->id]) : null),
                    'year_built' => $r->year_built, 'living_area_sqft' => $r->living_area_sqft]
                : ['make' => $r->make, 'model' => $r->model, 'model_year' => $r->model_year,
                    'stored_at' => isset($homes[$r->stored_at_property_id ?? '']) ? ['id' => $r->stored_at_property_id, 'name' => $homes[$r->stored_at_property_id]] : null];
            $rows[] = $row;
        }
        $active = array_filter($rows, fn ($r) => $r['status'] === 'owned');
        $sum = fn (string $k, ?array $xs = null) => array_reduce($xs ?? $active, fn ($c, $r) => $r[$k] === null ? $c : Dec::add($c, $r[$k]), '0');
        $byKind = [];
        foreach ($active as $r) {
            $byKind[$r['kind']] ??= ['kind' => $r['kind'], 'count' => 0, 'value' => '0'];
            $byKind[$r['kind']]['count']++;
            $byKind[$r['kind']]['value'] = Dec::add($byKind[$r['kind']]['value'], $r['value'] ?? '0');
        }
        usort($byKind, fn ($a, $b) => Dec::cmp($b['value'], $a['value']));
        $valuedWithCost = array_filter($active, fn ($r) => $r['gain'] !== null);

        return ['type' => $type, 'rows' => $rows, 'by_kind' => array_values($byKind), 'totals' => [
            'count' => count($active), 'value' => $sum('value'), 'debt' => $canDebt ? $sum('debt') : null, 'equity' => $canDebt ? $sum('equity') : null,
            'gain' => $valuedWithCost ? $sum('gain', $valuedWithCost) : null, 'cost' => $sum('cost'),
            'at_cost' => count(array_filter($active, fn ($r) => $r['at_cost'])), 'unvalued' => count(array_filter($active, fn ($r) => $r['value'] === null)),
            'property_tax' => $type === 'property' ? $sum('annual_property_tax') : null,
        ]];
    }

    private function debts(): array
    {
        if (! $this->ctx->canAny('debt')) {
            throw ApiError::forbidden();
        }
        $today = now()->toDateString();
        $debts = $this->ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->orderBy('name')->get();
        $names = [];
        $costs = [];
        foreach (['property' => ['properties', 'real_estate', 'purchase_price'], 'asset' => ['assets', 'assets', 'cost'], 'account' => ['accounts', 'ledger', null], 'policy' => ['insurance_policies', 'insurance', null]] as $t => [$table, $domain, $costField]) {
            $ids = $debts->where('collateral_type', $t)->pluck('collateral_id')->filter()->all();
            if ($ids && $this->ctx->canAny($domain)) {
                foreach ($this->ctx->constrain(DB::table($table), $domain, 'read')->whereIn('id', $ids)->get(array_filter(['id', 'name', $costField])) as $x) {
                    $names[$t.'|'.$x->id] = $x->name;
                    $costs[$t.'|'.$x->id] = $costField && $x->{$costField} !== null ? Dec::norm($x->{$costField}) : null;
                }
            }
        }
        $nw = new NetWorthService;
        $rows = [];
        foreach ($debts as $l) {
            $bal = $l->current_balance !== null ? Dec::norm($l->current_balance) : null;
            $col = null;
            if (in_array($l->collateral_type, ['property', 'asset'], true) && isset($names[$l->collateral_type.'|'.$l->collateral_id])) {
                $key = $l->collateral_type.'|'.$l->collateral_id;
                [$v, $method] = $nw->valuation($l->collateral_type, $l->collateral_id, $today);
                // Same fallback as the Assets/Real estate overviews and the financing card: unvalued collateral counts at cost.
                if ($v === null && $costs[$key] !== null) {
                    [$v, $method] = [$costs[$key], $l->collateral_type === 'property' ? 'purchase price' : 'cost'];
                }
                $col = ['type' => $l->collateral_type, 'id' => $l->collateral_id, 'name' => $names[$key], 'value' => $v, 'value_method' => $method];
            } elseif ($l->collateral_type && $l->collateral_type !== 'none' && isset($names[$l->collateral_type.'|'.$l->collateral_id])) {
                $col = ['type' => $l->collateral_type, 'id' => $l->collateral_id, 'name' => $names[$l->collateral_type.'|'.$l->collateral_id], 'value' => null, 'value_method' => 'missing'];
            }
            $orig = $l->original_principal !== null ? Dec::norm($l->original_principal) : null;
            $rows[] = ['id' => $l->id, 'name' => $l->name, 'kind' => $l->kind, 'lender' => $l->lender, 'status' => $l->status, 'contingent' => (bool) $l->contingent || $l->kind === 'guarantee',
                'balance' => $bal, 'balance_as_of' => $l->balance_as_of, 'original_principal' => $orig, 'rate' => $l->interest_rate, 'rate_type' => $l->rate_type,
                'payment' => $l->payment_amount !== null ? Dec::norm($l->payment_amount) : null, 'payment_frequency' => $l->payment_frequency,
                'monthly_payment' => $l->payment_amount !== null && isset(self::MONTHLY[$l->payment_frequency]) ? Dec::round(Dec::mul(Dec::norm($l->payment_amount), self::MONTHLY[$l->payment_frequency]), 2) : null,
                'maturity_on' => $l->maturity_on, 'credit_limit' => $l->credit_limit !== null ? Dec::norm($l->credit_limit) : null, 'collateral' => $col,
                'ltv' => $col && $col['value'] && $bal !== null && Dec::cmp($col['value'], '0') > 0 ? Dec::round(Dec::div($bal, $col['value'], 8), 4) : null,
                'paid_down' => $orig && $bal !== null && Dec::cmp($orig, '0') > 0 ? Dec::round(Dec::div(Dec::sub($orig, $bal), $orig, 8), 4) : null];
        }
        $active = array_filter($rows, fn ($r) => $r['status'] === 'active' && ! $r['contingent']);
        $balance = array_reduce($active, fn ($c, $r) => Dec::add($c, $r['balance'] ?? '0'), '0');
        $weighted = array_reduce(array_filter($active, fn ($r) => $r['rate'] !== null && $r['balance'] !== null), fn ($c, $r) => Dec::add($c, Dec::mul($r['balance'], Dec::norm($r['rate'], 10), 10)), '0');
        $rated = array_reduce(array_filter($active, fn ($r) => $r['rate'] !== null && $r['balance'] !== null), fn ($c, $r) => Dec::add($c, $r['balance']), '0');
        $byKind = [];
        foreach ($active as $r) {
            $byKind[$r['kind']] ??= ['kind' => $r['kind'], 'count' => 0, 'value' => '0'];
            $byKind[$r['kind']]['count']++;
            $byKind[$r['kind']]['value'] = Dec::add($byKind[$r['kind']]['value'], $r['balance'] ?? '0');
        }
        usort($byKind, fn ($a, $b) => Dec::cmp($b['value'], $a['value']));

        return ['type' => 'liability', 'rows' => $rows, 'by_kind' => array_values($byKind), 'totals' => [
            'count' => count($active), 'balance' => $balance, 'monthly_payment' => array_reduce($active, fn ($c, $r) => $r['monthly_payment'] === null ? $c : Dec::add($c, $r['monthly_payment']), '0'),
            'weighted_rate' => Dec::cmp($rated, '0') > 0 ? Dec::round(Dec::div($weighted, $rated, 10), 6) : null,
            'secured' => array_reduce(array_filter($active, fn ($r) => $r['collateral'] !== null), fn ($c, $r) => Dec::add($c, $r['balance'] ?? '0'), '0'),
            'missing_payment' => count(array_filter($active, fn ($r) => $r['monthly_payment'] === null && $r['payment_frequency'] !== 'none')),
        ]];
    }
}
