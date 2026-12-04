<?php

namespace App\Services\Valuation;

use App\Services\DebtSchedule;
use App\Services\NetWorthService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Value & loans for a home or an asset: today's value, its history and projection, the loans it secures with their
 * balances over time, and the resulting equity and loan-to-value year by year. Planning view: the yearly series and
 * projections are floats; today's figures are decimals from the ledger.
 */
final class ValueEquityService
{
    public const TYPES = ['property' => ['properties', 'real_estate'], 'asset' => ['assets', 'assets']];

    /** The forecast's default yearly change for homes (resources/js/lib/forecast.ts DEFAULT_GROWTH.real_estate). */
    public const PROPERTY_RATE = 0.03;

    private const AHEAD = 20;

    public function __construct(private readonly AccessContext $ctx) {}

    public function profile(string $type, string $id): array
    {
        $s = $this->subject($type, $id, 'read');
        $today = now()->toDateString();
        $year = (int) now()->year;
        $assetProfile = $type === 'asset' && AssetCurves::supported($s->kind) ? (new AssetValuationService($this->ctx))->profile($s->id) : null;
        $cost = $type === 'property' ? $s->purchase_price : $s->cost;
        [$value, $method, $asOf] = app(NetWorthService::class)->valuation($type, $s->id, $today);
        $current = $value !== null ? DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', $type)->where('subject_id', $s->id)
            ->where('purpose', 'market')->where('status', 'accepted')->where('as_of', '<=', $today)->whereNull('archived_at')->orderByDesc('as_of')->orderByDesc('created_at')->first() : null;
        if ($value === null && $assetProfile && $assetProfile['value'] !== null) {
            [$value, $method, $asOf] = [$assetProfile['value'], $assetProfile['basis'], null];
        } elseif ($value === null && $cost !== null) {
            [$value, $method, $asOf] = [Dec::norm($cost), $type === 'property' ? 'purchase price' : 'cost', $s->acquired_on];
        }
        $rate = $type === 'asset' ? ($assetProfile['rate'] ?? (new AssetValuationService($this->ctx))->rate($s)) : $this->propertyRate($s);

        // Valuation history: purchase, then accepted market valuations.
        $points = [];
        if ($cost !== null && $s->acquired_on) {
            $points[] = ['as_of' => substr((string) $s->acquired_on, 0, 10), 'value' => (float) $cost, 'source' => $type === 'property' ? 'Purchase price' : 'Cost'];
        }
        foreach (DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', $type)->where('subject_id', $s->id)->where('purpose', 'market')
            ->where('status', 'accepted')->whereNull('archived_at')->where('as_of', '<=', $today)->orderBy('as_of')->get() as $v) {
            $points[] = ['as_of' => $v->as_of, 'value' => (float) $v->value, 'source' => $v->method];
        }
        usort($points, fn ($a, $b) => strcmp($a['as_of'], $b['as_of']));
        // Today's value closes the history so years in between follow a straight line, not a step.
        $line = $points;
        if ($value !== null) {
            $line[] = ['as_of' => $today, 'value' => (float) $value, 'source' => 'today'];
        }

        $loans = $this->loans($type, $s->id);
        $startYear = min(array_filter([$year, $points ? (int) substr($points[0]['as_of'], 0, 4) : null, ...array_map(fn ($l) => $l['start_year'], $loans)]));
        $startYear = max($startYear, $year - 30);
        $series = [];
        $floorKind = $type === 'asset' ? $s->kind : null;
        $proj = $value !== null ? AssetCurves::project((float) $value, $rate['rate'], self::AHEAD, $floorKind, $cost !== null ? (float) $cost : null, $year) : [];
        for ($y = $startYear; $y <= $year + self::AHEAD; $y++) {
            $v = match (true) {
                $y < $year => self::valueAt($line, "{$y}-12-31"),
                default => $proj[$y - $year]['value'] ?? null,
            };
            $owed = 0.0;
            foreach ($loans as $l) {
                $owed += $y < $year || $y > $year ? ($l['by_year'][$y] ?? 0.0) : (float) ($l['balance'] ?? 0);
            }
            $series[] = ['year' => $y, 'value' => $v !== null ? round($v, 2) : null, 'owed' => round($owed, 2), 'equity' => $v !== null ? round($v - $owed, 2) : null,
                'ltv' => $v ? round($owed / $v, 4) : null, 'projected' => $y > $year];
        }
        $debt = array_reduce($loans, fn ($c, $l) => Dec::add($c, $l['balance'] ?? '0'), '0');

        return [
            'type' => $type, 'id' => $s->id, 'name' => $s->name, 'kind' => $s->kind,
            'value' => $value, 'method' => $method, 'as_of' => $asOf, 'low' => $current?->low !== null ? Dec::norm($current->low) : ($assetProfile['low'] ?? null),
            'high' => $current?->high !== null ? Dec::norm($current->high) : ($assetProfile['high'] ?? null), 'cost' => $cost !== null ? Dec::norm($cost) : null, 'acquired_on' => $s->acquired_on,
            'owed' => $debt, 'equity' => $value !== null ? Dec::sub($value, $debt) : null,
            'ltv' => $value !== null && Dec::cmp($value, '0') > 0 ? Dec::div($debt, $value, 4) : null,
            'rate' => $rate, 'loans' => array_map(fn ($l) => array_diff_key($l, ['by_year' => 1]), $loans), 'loans_visible' => $this->ctx->canAny('debt'),
            'history' => $points, 'series' => $series, 'year' => $year,
            'ai' => $assetProfile ? ['enabled' => $assetProfile['ai']['enabled'], 'last_run' => $assetProfile['ai']['last_run'], 'error' => $assetProfile['ai']['error'],
                'pending' => $assetProfile['ai']['pending'], 'rationale' => $assetProfile['rationale'], 'confidence' => $assetProfile['confidence'], 'basis' => $assetProfile['basis'],
                'proposed' => $assetProfile['proposed'], 'refresh_days' => $assetProfile['ai']['refresh_days']] : null,
            'insurance' => $this->insurance($type, $s),
            'proposed_valuations' => DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', $type)->where('subject_id', $s->id)
                ->where('status', 'proposed')->whereNull('archived_at')->count(),
            'note' => 'Planning view: past years use the latest accepted valuation (or purchase price) at year end; future years grow today\'s value at the yearly rate, and loans follow their payment schedules.',
        ];
    }

    /**
     * The insurance track, separate from market value: the replacement/insured value, whether it is a formal appraisal,
     * and the scheduled limits that name this item (only read with insurance access).
     */
    private function insurance(string $type, object $s): ?array
    {
        $iv = InsuredValue::for($this->ctx->workspace->id, $type, $s->id);
        $lines = $this->ctx->canAny('insurance') ? InsuredValue::scheduled($this->ctx->workspace->id, $type, $s->id) : [];
        if ($type === 'property') {
            $lines = array_values(array_filter($lines, fn ($l) => preg_match('/dwelling|coverage a\b/i', (string) $l['coverage'])));
        }
        if (! $iv && ! $lines) {
            return null;
        }
        $limit = null;
        foreach ($lines as $l) {
            $limit = $l['limit'] !== null && ($limit === null || Dec::cmp($l['limit'], $limit) > 0) ? $l['limit'] : $limit;
        }

        return ['value' => $iv['value'] ?? null, 'purpose' => $iv['purpose'] ?? null, 'method' => $iv['method'] ?? null, 'as_of' => $iv['as_of'] ?? null,
            'appraisal' => $iv['appraisal'] ?? false, 'appraised_on' => $iv['appraised_on'] ?? null, 'lines' => $lines, 'limit' => $limit,
            'short' => $iv && $limit !== null && Dec::cmp($limit, $iv['value']) < 0 ? Dec::sub($iv['value'], $limit) : null,
            'visible' => $this->ctx->canAny('insurance')];
    }

    /** Owner's yearly change for a home (null clears it back to the default). */
    public function setPropertyRate(string $id, ?float $rate, ?string $note): array
    {
        $p = $this->subject('property', $id, 'write');
        if ($rate !== null && ($rate < -0.3 || $rate > 0.3)) {
            throw new ApiError('validation_failed', 'Use a yearly change between −30% and +30%.', 422, ['rate' => ['out of range']]);
        }
        DB::table('properties')->where('id', $p->id)->update(['value_rate' => $rate, 'value_rate_source' => $rate === null ? null : 'owner',
            'value_rate_note' => $rate === null ? null : ($note ? mb_substr($note, 0, 500) : null), 'edit_version' => $p->edit_version + 1, 'updated_by' => $this->ctx->user->id, 'updated_at' => now()]);
        Audit::log('properties.value_rate_set', 'properties', $p->id, ['rate' => $rate], scopeId: $p->scope_id);

        return $this->profile('property', $p->id);
    }

    /** @return array{rate: float, source: string, note: ?string} */
    public function propertyRate(object $p): array
    {
        return $p->value_rate !== null
            ? ['rate' => (float) $p->value_rate, 'source' => 'owner', 'note' => $p->value_rate_note ?: null]
            : ['rate' => self::PROPERTY_RATE, 'source' => 'default', 'note' => 'Long-run US home-price growth has averaged about 3–4% a year; set your own for this market.'];
    }

    /** Active loans secured by the subject, each with its balance at every year end (history and projection). */
    private function loans(string $type, string $id): array
    {
        if (! $this->ctx->canAny('debt')) {
            return [];
        }
        $out = [];
        foreach ($this->ctx->constrain(DB::table('liabilities'), 'debt', 'read')->where('collateral_type', $type)->where('collateral_id', $id)->whereNull('archived_at')
            ->where('status', 'active')->orderBy('name')->get() as $l) {
            $balance = $l->current_balance !== null ? Dec::abs(Dec::norm($l->current_balance)) : null;
            $byYear = [];
            $start = (int) substr((string) ($l->origination_on ?: $l->first_payment_on ?: now()->toDateString()), 0, 4);
            $payoff = null;
            $schedule = null;
            try {
                $schedule = DebtSchedule::build($l, '0', $l->origination_on ? substr((string) $l->origination_on, 0, 10) : null);
            } catch (\Throwable $e) {
                report($e);
            }
            if ($schedule) {
                $rows = $schedule['rows'];
                usort($rows, fn ($a, $b) => strcmp($a['due'], $b['due']));
                foreach ($rows as $r) {
                    $byYear[(int) substr($r['due'], 0, 4)] = (float) $r['balance'];
                }
                $payoff = $schedule['payoff_date'];
                $first = $rows[0]['due'] ?? null;
                $opening = $l->original_principal !== null ? (float) Dec::abs(Dec::norm($l->original_principal)) : (float) $schedule['opening_balance'];
                if ($first) {
                    $start = min($start, (int) substr($first, 0, 4));
                    $byYear += [(int) substr($first, 0, 4) - 1 => $opening];
                }
                // Years after the last payment owe nothing; years before the first keep the opening balance.
                ksort($byYear);
                $last = array_key_last($byYear);
                // A loan whose payment doesn't cover interest has no payoff: its balance carries forward.
                $after = $schedule['amortizing'] && $payoff ? 0.0 : null;
                for ($y = (int) array_key_first($byYear); $y <= (int) now()->year + self::AHEAD; $y++) {
                    $byYear[$y] ??= $y > $last ? ($after ?? (float) $balance) : ($byYear[$y - 1] ?? $opening);
                }
            } elseif ($balance !== null) {
                for ($y = $start; $y <= (int) now()->year + self::AHEAD; $y++) {
                    $byYear[$y] = (float) $balance;
                }
            }
            $original = $l->original_principal !== null ? Dec::abs(Dec::norm($l->original_principal)) : null;
            $out[] = ['id' => $l->id, 'name' => $l->name, 'kind' => $l->kind, 'lender' => $l->lender, 'balance' => $balance, 'balance_as_of' => $l->balance_as_of,
                'rate' => $l->interest_rate !== null ? (float) $l->interest_rate : null, 'payment' => $l->payment_amount !== null ? Dec::norm($l->payment_amount) : null,
                'original' => $original, 'paid_down' => $original && $balance !== null && Dec::cmp($original, '0') > 0 ? round(1 - (float) $balance / (float) $original, 4) : null,
                'maturity_on' => $l->maturity_on, 'payoff_on' => $payoff, 'start_year' => $start, 'edit_version' => (int) $l->edit_version, 'by_year' => $byYear];
        }

        return $out;
    }

    /** Value on a date, interpolated between known points (null before the first one). */
    private static function valueAt(array $points, string $date): ?float
    {
        $prev = null;
        foreach ($points as $p) {
            if ($p['as_of'] === $date) {
                return $p['value'];
            }
            if ($p['as_of'] > $date) {
                if ($prev === null) {
                    return null;
                }
                $span = strtotime($p['as_of']) - strtotime($prev['as_of']);

                return $span > 0 ? $prev['value'] + ($p['value'] - $prev['value']) * (strtotime($date) - strtotime($prev['as_of'])) / $span : $p['value'];
            }
            $prev = $p;
        }

        return $prev['value'] ?? null;
    }

    private function subject(string $type, string $id, string $action): object
    {
        [$table, $domain] = self::TYPES[$type] ?? throw ApiError::notFound();
        $s = Str::isUlid($id) ? $this->ctx->constrain(DB::table($table), $domain, $action)->whereNull('archived_at')->where('id', $id)->first() : null;

        return $s ?? throw ApiError::notFound();
    }
}
