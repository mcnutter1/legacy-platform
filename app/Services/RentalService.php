<?php

namespace App\Services;

use App\Services\RealEstate\Depreciation;
use App\Services\RealEstate\RentalUse;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rental properties run as a business: the year's rents, fees, expenses, day counts and depreciation (the Schedule E
 * view), a P&L by month and by year, and upcoming stays. Property facts (records, loans, value, title) stay on the property.
 */
final class RentalService
{
    public const KINDS = ['rental_ltr', 'rental_str', 'mixed', 'second_home', 'commercial'];

    private const SECTIONS = ['income' => 'Rental income', 'cogs' => 'Platform fees', 'expense' => 'Operating expenses'];

    private const INCOME = ['gross_rent' => 'Rent', 'cleaning_fee' => 'Cleaning fees', 'damage_recovery' => 'Damage recoveries', 'refund' => 'Refunds'];

    private ?Collection $conns = null;

    public function __construct(private readonly AccessContext $ctx) {}

    /** Rental-kind properties with stays in the year or a PMS connection. */
    public function list(int $y): array
    {
        $out = [];
        foreach ($this->ctx->constrain(DB::table('properties'), 'real_estate')->whereNull('archived_at')->whereIn('kind', self::KINDS)->orderBy('name')->get() as $p) {
            $hasStays = DB::table('property_stays')->where('property_id', $p->id)->whereNull('archived_at')->where('check_out', '>', "{$y}-01-01")->where('check_in', '<=', "{$y}-12-31")->exists();
            if ($hasStays || $this->connection($p->id)) {
                $out[] = $this->summary($p, $y);
            }
        }

        return $out;
    }

    public function show(string $id, int $y): array
    {
        $p = $this->ctx->constrain(DB::table('properties'), 'real_estate')->whereNull('archived_at')->where('id', $id)->first() ?? throw ApiError::notFound();
        $prior = $this->summary($p, $y - 1);
        $next = DB::table('property_stays')->where('property_id', $id)->whereNull('archived_at')->where('cancelled', false)->where('check_in', '>=', now()->toDateString())
            ->orderBy('check_in')->limit(6)->get(['id', 'check_in', 'check_out', 'kind', 'channel', 'payout', 'gross_rent']);

        return $this->summary($p, $y) + [
            'address' => $p->normalized_address ?? trim(implode(', ', array_filter([$p->city ?? null, $p->state ?? null]))),
            'prior' => ['rents' => $prior['rents'], 'net' => $prior['net'], 'days' => $prior['days']],
            'upcoming' => $next->map(fn ($s) => ['id' => $s->id, 'check_in' => substr((string) $s->check_in, 0, 10), 'check_out' => substr((string) $s->check_out, 0, 10), 'kind' => $s->kind,
                'channel' => $s->channel, 'amount' => $s->payout ?? $s->gross_rent])->values()->all(),
            'pnl' => $this->pnl($p, $y),
        ];
    }

    private function summary(object $p, int $y): array
    {
        $stays = DB::table('property_stays')->where('property_id', $p->id)->whereNull('archived_at')->where('check_out', '>', "{$y}-01-01")->where('check_in', '<=', "{$y}-12-31")->get();
        $conn = $this->connection($p->id);
        $use = RentalUse::year($p, $y);
        $rents = $use['rents'];
        $fees = $use['platform_fees'];
        $days = ['rental' => $use['days']['rental'], 'personal' => $use['days']['personal'], 'owner_maintenance' => $use['days']['maintenance'], 'blocked' => $use['days']['blocked'],
            'available_unrented' => $use['days']['available_unrented']];
        $exp = DB::table('property_expenses')->where('property_id', $p->id)->whereNull('archived_at')->whereBetween('incurred_on', ["{$y}-01-01", "{$y}-12-31"])
            ->selectRaw('treatment, SUM(amount) as total, COUNT(*) as n')->groupBy('treatment')->get()->keyBy('treatment');
        $byCategory = DB::table('property_expenses')->where('property_id', $p->id)->whereNull('archived_at')->where('treatment', 'expense')
            ->whereBetween('incurred_on', ["{$y}-01-01", "{$y}-12-31"])->selectRaw('category, SUM(amount) as total')->groupBy('category')->pluck('total', 'category')
            ->map(fn ($v) => Dec::round(Dec::norm((string) $v), 2))->sortKeys()->all();
        $guest = $stays->where('cancelled', false)->where(fn ($s) => (RentalUse::KINDS[$s->kind][0] ?? null) === 'rental');

        return ['property_id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'rents' => Dec::round($rents, 2), 'platform_fees' => Dec::round($fees, 2),
            'expenses' => Dec::round(Dec::norm((string) ($exp['expense']->total ?? '0')), 2), 'improvements' => Dec::round(Dec::norm((string) ($exp['improvement']->total ?? '0')), 2),
            'undetermined' => (int) ($exp['undetermined']->n ?? 0), 'undetermined_amount' => Dec::round(Dec::norm((string) ($exp['undetermined']->total ?? '0')), 2),
            'days' => $days, 'stays' => $stays->count(), 'guest_stays' => $guest->count(), 'expenses_by_category' => (object) $byCategory,
            'net' => Dec::round(Dec::sub(Dec::sub($rents, $fees), Dec::norm((string) ($exp['expense']->total ?? '0'))), 2),
            'depreciation' => Depreciation::forYear($p, $y)['total'],
            'connection' => $conn ? ['id' => $conn->id, 'label' => $conn->label, 'status' => $conn->status, 'last_success_at' => $conn->last_success_at,
                'reconciliation' => collect((json_decode((string) $conn->last_sync_stats, true) ?: [])['reconciliation'] ?? [])->firstWhere('year', $y)] : null];
    }

    /**
     * Rents by check-in month (gross rent, cleaning, damage recoveries, less refunds), platform fees, and deductible
     * expenses by category (plus unclassified ones); improvements are capitalized and depreciation is annual, so both stay out.
     */
    private function pnl(object $p, int $y): array
    {
        $rows = [];
        $incomeKinds = array_keys(array_filter(RentalUse::KINDS, fn ($k) => $k[1]));
        foreach (DB::table('property_stays')->where('property_id', $p->id)->whereNull('archived_at')->where('cancelled', false)->whereIn('kind', $incomeKinds)->get() as $s) {
            $on = substr((string) $s->check_in, 0, 10);
            foreach (self::INCOME as $f => $name) {
                if ($s->{$f} !== null && ! Dec::isZero(Dec::norm($s->{$f}))) {
                    $rows[] = ['on' => $on, 'type' => 'income', 'key' => $f, 'name' => $name, 'amount' => $f === 'refund' ? Dec::neg(Dec::norm($s->{$f})) : Dec::norm($s->{$f})];
                }
            }
            if ($s->platform_fee !== null && ! Dec::isZero(Dec::norm($s->platform_fee))) {
                $rows[] = ['on' => $on, 'type' => 'cogs', 'key' => 'platform_fee', 'name' => 'Platform fees', 'amount' => Dec::norm($s->platform_fee)];
            }
        }
        foreach (DB::table('property_expenses')->where('property_id', $p->id)->whereNull('archived_at')->whereIn('treatment', ['expense', 'undetermined'])->get() as $e) {
            $cat = $e->treatment === 'undetermined' ? 'unclassified' : ($e->category ?: 'other');
            $rows[] = ['on' => substr((string) $e->incurred_on, 0, 10), 'type' => 'expense', 'key' => $cat,
                'name' => $e->treatment === 'undetermined' ? 'Not yet classified (repair or improvement)' : ucfirst(str_replace('_', ' ', $cat)), 'amount' => Dec::norm((string) $e->amount)];
        }
        $rows = collect($rows);
        $years = $rows->map(fn ($r) => (int) substr($r['on'], 0, 4))->unique()->sort()->values()->all();
        $asOf = $rows->filter(fn ($r) => str_starts_with($r['on'], (string) $y) && $r['on'] <= now()->toDateString())->max('on');
        $cutoff = $y === (int) now()->year && $asOf ? substr((string) $asOf, 5, 5) : '12-31';
        $months = array_map(fn ($m) => sprintf('%d-%02d', $y, $m), range(1, 12));
        $agg = fn (Collection $rs, callable $col) => $rs->groupBy(fn ($r) => $r['type'].'|'.$r['key'].'|'.$col($r))
            ->map(fn ($g) => (object) ['account_type' => $g->first()['type'], 'key' => $g->first()['key'], 'name' => $g->first()['name'], 'code' => null, 'col' => $col($g->first()),
                'total' => Dec::add('0', ...$g->pluck('amount')->all())])->values();
        $inYear = $rows->filter(fn ($r) => str_starts_with($r['on'], (string) $y));
        $prior = $rows->filter(fn ($r) => $r['on'] >= ($y - 1).'-01-01' && $r['on'] <= ($y - 1).'-'.$cutoff);

        return ['year' => $y, 'years' => $years, 'as_of' => $asOf, 'prior_through' => ($y - 1).'-'.$cutoff, 'months' => $months,
            'monthly' => BusinessService::grid($agg($inYear, fn ($r) => substr($r['on'], 0, 7))->concat($agg($prior, fn () => 'prior')), $months, true, self::SECTIONS),
            'annual' => BusinessService::grid($agg($rows, fn ($r) => substr($r['on'], 0, 4)), array_map('strval', $years), false, self::SECTIONS),
            'depreciation' => collect($years)->mapWithKeys(fn ($yr) => [(string) $yr => Depreciation::forYear($p, $yr)['total']])->all()];
    }

    private function connection(string $propertyId): ?object
    {
        $this->conns ??= $this->ctx->canAny('ledger') ? $this->ctx->constrain(DB::table('source_connections'), 'ledger')->whereNull('archived_at')->where('provider', 'property_manager')->get() : collect();

        return $this->conns->first(fn ($c) => ((json_decode((string) $c->config, true) ?: [])['property_id'] ?? null) === $propertyId);
    }
}
