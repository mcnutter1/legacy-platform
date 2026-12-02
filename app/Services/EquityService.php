<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Equity compensation lifecycle: tranche generation, exercise/vest/settle events and share conservation. */
final class EquityService
{
    public const TYPE_LABELS = [
        'common_stock' => 'Common Stock', 'iso' => 'Incentive Stock Options', 'nso' => 'Non-Qualified Stock Options', 'rsu' => 'Restricted Stock Units',
        'psu' => 'Performance Stock Units', 'rsa' => 'Restricted Stock Award', 'miu' => 'Management Incentive Units', 'profits_interest' => 'Profits Interest',
        'espp' => 'Employee Stock Purchase Plan', 'carry' => 'Carried Interest', 'sar' => 'Stock Appreciation Rights', 'phantom' => 'Phantom Stock',
    ];

    /**
     * Price per share for a grant: market price (public symbol), latest company valuation, last event FMV, or FMV at grant.
     *
     * @return array{0: float|null, 1: string|null}
     */
    public static function sharePrice(AccessContext $ctx, object $g): array
    {
        if ($g->symbol) {
            $last = DB::table('instruments')->where('workspace_id', $g->workspace_id)->where('symbol', $g->symbol)->whereNotNull('last_price')->orderByDesc('last_price_on')->first(['last_price', 'last_price_on']);
            if ($last) {
                return [(float) $last->last_price, 'market price '.$last->last_price_on];
            }
        }
        $v = $ctx->constrain(DB::table('company_valuations'), 'compensation', 'read')->whereNull('archived_at')->where('company_name', $g->company_name)->orderByDesc('as_of')->first();
        if ($v) {
            return [(float) $v->price_per_share, "{$v->kind} valuation {$v->as_of}"];
        }
        $m = self::exitModel($ctx, $g->company_name);
        if ($m && ($px = self::exitPrice($m)) !== null) {
            return [(float) $px, 'exit model at '.self::compactMoney(self::exitValue($m) ?? '0').' company value'];
        }
        $fmv = DB::table('equity_events')->where('grant_id', $g->id)->whereNotNull('fmv')->whereNull('archived_at')->orderByDesc('event_date')->first(['fmv', 'event_date']);
        if ($fmv) {
            return [(float) $fmv->fmv, 'last event '.$fmv->event_date];
        }

        return $g->fmv_at_grant !== null ? [(float) $g->fmv_at_grant, 'value at grant'] : [null, null];
    }

    public static function exitModel(AccessContext $ctx, string $company): ?object
    {
        return $ctx->constrain(DB::table('equity_exit_models'), 'compensation', 'read')->whereNull('archived_at')->where('company_name', $company)->orderByDesc('updated_at')->first();
    }

    public static function isProfitsInterest(?string $type): bool
    {
        return in_array($type, ['miu', 'profits_interest'], true);
    }

    /** Company value for an exit model: the stated value, else EBITDA × multiple, else ARR × revenue multiple. */
    public static function exitValue(object $m): ?string
    {
        if ($m->company_value !== null && Dec::cmp(Dec::norm($m->company_value), '0') > 0) {
            return Dec::norm($m->company_value);
        }
        if (($m->ebitda ?? null) !== null && ($m->ebitda_multiple ?? null) !== null) {
            return Dec::mul(Dec::norm($m->ebitda), Dec::norm($m->ebitda_multiple, 8));
        }
        if ($m->arr !== null && $m->revenue_multiple !== null) {
            return Dec::mul(Dec::norm($m->arr), Dec::norm($m->revenue_multiple, 8));
        }

        return null;
    }

    /** Per-share value at exit: entry price × MOIC, where MOIC = (company value − net debt) ÷ invested capital. */
    public static function exitPrice(object $m, ?string $companyValue = null): ?string
    {
        $value = $companyValue ?? self::exitValue($m);
        if ($value === null || $m->invested_capital === null || Dec::isZero(Dec::norm($m->invested_capital)) || $m->entry_share_price === null) {
            return null;
        }
        $equity = Dec::sub($value, Dec::norm($m->net_debt ?? '0'));
        $moic = Dec::div($equity, Dec::norm($m->invested_capital), 10);

        return Dec::round(Dec::mul(Dec::norm($m->entry_share_price, 8), $moic, 10), 4);
    }

    /** Share of performance tranches expected to vest at the model's value: all at or above the MOIC hurdle, else the below-hurdle share. */
    public static function performanceShare(?object $m): string
    {
        if (! $m || $m->performance_hurdle_moic === null || $m->below_hurdle_vesting === null || ($value = self::exitValue($m)) === null || Dec::isZero(Dec::norm($m->invested_capital ?? '0'))) {
            return '1';
        }
        $moic = Dec::div(Dec::sub($value, Dec::norm($m->net_debt ?? '0')), Dec::norm($m->invested_capital), 10);

        return Dec::cmp($moic, Dec::norm($m->performance_hurdle_moic, 8)) >= 0 ? '1' : Dec::norm($m->below_hurdle_vesting, 8);
    }

    private static function compactMoney(string $v): string
    {
        $f = (float) $v;

        return $f >= 1e9 ? '$'.round($f / 1e9, 2).'B' : ($f >= 1e6 ? '$'.round($f / 1e6, 1).'M' : '$'.number_format($f));
    }

    /**
     * Units and value of one grant on a date. Time-based tranches are vested or unvested by date; performance, liquidity
     * and double-trigger tranches are contingent until marked vested. Options are valued at the spread over each
     * tranche's own strike (repricings), profits interests (MIUs) above their participation threshold, and exercised
     * options and settled shares no longer count as held.
     */
    public static function grantValue(object $g, $tranches, ?float $price, string $asOf, string $contingentShare = '1'): array
    {
        $isOption = in_array($g->grant_type, ['iso', 'nso', 'sar'], true);
        $threshold = self::isProfitsInterest($g->grant_type) && ($g->participation_threshold ?? null) !== null ? Dec::norm($g->participation_threshold, 8) : null;
        $px = $price === null ? null : Dec::norm(number_format($price, 8, '.', ''), 8);
        $out = ['vested_units' => '0', 'unvested_units' => '0', 'contingent_units' => '0', 'exercised_units' => '0', 'settled_units' => '0',
            'vested_value' => $px === null ? null : '0', 'unvested_value' => $px === null ? null : '0', 'contingent_value' => $px === null ? null : '0',
            'vested_exercise_cost' => '0', 'next_vest' => null, 'tranches' => []];
        $each = function (string $units, ?string $strike) use ($isOption, $px, $threshold): ?string {
            if ($px === null) {
                return null;
            }
            $per = $isOption ? Dec::sub($px, $strike ?? '0') : Dec::sub($px, $threshold ?? '0');

            return Dec::cmp($per, '0') > 0 ? Dec::mul($units, $per) : '0';
        };
        if (count($tranches) === 0) {
            $out['vested_units'] = Dec::norm($g->units, 10);
            $out['vested_value'] = $each($out['vested_units'], $g->strike_price !== null ? Dec::norm($g->strike_price, 8) : null);

            return $out;
        }
        foreach ($tranches as $t) {
            if ($t->status === 'forfeited') {
                continue;
            }
            $units = Dec::norm($t->units, 10);
            $strike = $t->strike_price ?? $g->strike_price;
            $strike = $strike !== null ? Dec::norm($strike, 8) : null;
            $done = Dec::norm(($isOption ? $t->units_exercised : $t->units_settled) ?? '0', 10);
            $out['exercised_units'] = Dec::add($out['exercised_units'], Dec::norm($t->units_exercised ?? '0', 10));
            $out['settled_units'] = Dec::add($out['settled_units'], Dec::norm($t->units_settled ?? '0', 10));
            $contingent = ($t->condition ?? 'time') !== 'time' && $t->status !== 'vested';
            // A tranche marked vested still only counts from its vest date when valuing a past date (net-worth history).
            $vested = ! $contingent && ($t->vest_date <= $asOf || ($t->status === 'vested' && $asOf >= now()->toDateString()));
            $bucket = $contingent ? 'contingent' : ($vested ? 'vested' : 'unvested');
            $count = $vested ? Dec::sub($units, $done) : ($contingent ? Dec::mul($units, $contingentShare, 10) : $units);
            if (Dec::cmp($count, '0') < 0) {
                $count = '0';
            }
            $out[$bucket.'_units'] = Dec::add($out[$bucket.'_units'], $units);
            $val = $each($count, $strike);
            if ($val !== null) {
                $out[$bucket.'_value'] = Dec::add($out[$bucket.'_value'], $val);
            }
            if ($vested && $isOption && $strike !== null) {
                $out['vested_exercise_cost'] = Dec::add($out['vested_exercise_cost'], Dec::mul($count, $strike));
            }
            if ($bucket === 'unvested' && $out['next_vest'] === null) {
                $out['next_vest'] = ['date' => $t->vest_date, 'units' => $units, 'value' => $val === null ? null : Dec::round($val, 2)];
            }
            $out['tranches'][] = ['id' => $t->id, 'vest_date' => $t->vest_date, 'units' => $units, 'strike_price' => $strike, 'condition' => $t->condition ?? 'time',
                'status' => $t->status, 'done_units' => $done, 'bucket' => $bucket];
        }
        foreach (['vested_value', 'unvested_value', 'contingent_value', 'vested_exercise_cost'] as $k) {
            $out[$k] = $out[$k] === null ? null : Dec::round($out[$k], 2);
        }

        return $out;
    }

    /** Generate time-based tranches from vesting terms {cliff_months, total_months, frequency_months}. Replaces scheduled tranches only. */
    public function generateTranches(AccessContext $ctx, string $grantId): array
    {
        $g = $ctx->constrain(DB::table('equity_grants'), 'compensation', 'write')->where('id', $grantId)->first();
        if (! $g) {
            throw ApiError::notFound();
        }
        $v = json_decode((string) $g->vesting, true) ?: [];
        $total = (int) ($v['total_months'] ?? 48);
        $cliff = (int) ($v['cliff_months'] ?? 12);
        $freq = max(1, (int) ($v['frequency_months'] ?? 1));
        $condition = $v['condition'] ?? 'time';
        $start = $g->vest_start_date ?: $g->grant_date;
        if ($total <= 0 || $cliff > $total) {
            throw new ApiError('validation_failed', 'Vesting terms are invalid.');
        }
        $units = Dec::norm($g->units, 10);
        $dates = [];
        for ($m = $cliff ?: $freq; $m <= $total; $m += $freq) {
            $dates[] = $m;
        }
        if (! in_array($total, $dates, true)) {
            $dates[] = $total;
        }
        $rows = [];
        $allocated = '0';
        // Whole units unless the grant is too small (or fractional) to split evenly, e.g. MIUs counted as % of the company.
        $scale = Dec::cmp($units, (string) count($dates)) >= 0 && bccomp(bcmod($units, '1', 10), '0', 10) === 0 ? 0 : 6;
        foreach ($dates as $i => $m) {
            $cumulative = bcdiv(bcmul($units, (string) $m, 10), (string) $total, $scale);
            $u = $i === array_key_last($dates) ? bcsub($units, $allocated, 10) : bcsub($cumulative, $allocated, 10);
            $allocated = bcadd($allocated, $u, 10);
            $rows[] = ['vest_date' => date('Y-m-d', strtotime($start." +{$m} months")), 'units' => $u];
        }

        return DB::transaction(function () use ($ctx, $g, $rows, $condition) {
            // Untouched tranches are replaced, including ones the schedule already vested; exercised/settled or event-linked ones stay.
            DB::table('equity_tranches')->where('grant_id', $g->id)->whereIn('status', ['scheduled', 'vested'])->where('units_exercised', 0)->where('units_settled', 0)
                ->whereNotIn('id', DB::table('equity_events')->where('grant_id', $g->id)->whereNotNull('tranche_id')->select('tranche_id'))->delete();
            foreach ($rows as $r) {
                DB::table('equity_tranches')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $g->workspace_id, 'scope_id' => $g->scope_id, 'grant_id' => $g->id,
                    'vest_date' => $r['vest_date'], 'units' => $r['units'], 'condition' => $condition, 'status' => 'scheduled',
                    'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
            }
            Audit::log('equity.tranches_generated', 'equity_grant', $g->id, ['count' => count($rows)], scopeId: $g->scope_id);
            $vested = self::vestDue($g->id);

            return ['tranches' => count($rows), 'vested' => $vested['tranches_vested']];
        });
    }

    /**
     * Marks time-based tranches vested once their vest date arrives (in the workspace's time zone) and active grants with
     * nothing left to vest as fully vested. Performance/liquidity/double-trigger tranches, and tranches dated after the
     * job ended, need a person's decision and are left scheduled (they surface as action items). System task: no
     * per-user access applies, so it only changes status, never values.
     *
     * @return array{tranches_vested: int, grants_fully_vested: int}
     */
    public static function vestDue(?string $grantId = null): array
    {
        $out = ['tranches_vested' => 0, 'grants_fully_vested' => 0];
        $grants = DB::table('equity_grants')->whereNull('archived_at')->where('status', 'active')->when($grantId, fn ($q) => $q->where('id', $grantId))->get();
        $zones = DB::table('workspaces')->whereIn('id', $grants->pluck('workspace_id')->unique())->pluck('timezone', 'id');
        $ended = DB::table('employments')->whereIn('id', $grants->pluck('employment_id')->filter()->unique())->whereNotNull('end_on')->pluck('end_on', 'id');
        foreach ($grants as $g) {
            $today = now(self::zone($zones[$g->workspace_id] ?? null))->toDateString();
            $due = DB::table('equity_tranches')->where('grant_id', $g->id)->whereNull('archived_at')->where('status', 'scheduled')->where('condition', 'time')
                ->where('vest_date', '<=', $today)->when(isset($ended[$g->employment_id ?? '']), fn ($q) => $q->where('vest_date', '<=', $ended[$g->employment_id]))
                ->pluck('vest_date', 'id');
            DB::transaction(function () use ($g, $due, &$out) {
                if ($due->isNotEmpty()) {
                    DB::table('equity_tranches')->whereIn('id', $due->keys())->where('status', 'scheduled')
                        ->update(['status' => 'vested', 'updated_at' => now(), 'edit_version' => DB::raw('edit_version + 1')]);
                    Audit::log('equity.tranches_vested', 'equity_grant', $g->id, ['count' => $due->count(), 'through' => $due->max()], $g->workspace_id, $g->scope_id);
                    $out['tranches_vested'] += $due->count();
                }
                $left = DB::table('equity_tranches')->where('grant_id', $g->id)->whereNull('archived_at')->selectRaw("SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) as open, SUM(CASE WHEN status = 'vested' THEN 1 ELSE 0 END) as done")->first();
                if ((int) ($left->open ?? 0) === 0 && (int) ($left->done ?? 0) > 0) {
                    DB::table('equity_grants')->where('id', $g->id)->where('status', 'active')->update(['status' => 'fully_vested', 'updated_at' => now(), 'edit_version' => DB::raw('edit_version + 1')]);
                    Audit::log('equity.grant_fully_vested', 'equity_grant', $g->id, [], $g->workspace_id, $g->scope_id);
                    $out['grants_fully_vested']++;
                }
            });
        }

        return $out;
    }

    private static function zone(?string $tz): string
    {
        return $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'America/New_York';
    }

    /** Record exercise/settlement while conserving units: exercised options and issued shares never both count. */
    public function recordEvent(AccessContext $ctx, string $grantId, array $data): string
    {
        $g = $ctx->constrain(DB::table('equity_grants'), 'compensation', 'write')->where('id', $grantId)->first();
        if (! $g) {
            throw ApiError::notFound();
        }
        $kind = (string) ($data['kind'] ?? '');
        $units = Dec::norm($data['units'] ?? '0', 10);
        if (! in_array($kind, ['vest', 'exercise', 'settle', 'sell', 'sell_to_cover', 'forfeit', 'expire', 'purchase'], true) || bccomp($units, '0', 10) <= 0) {
            throw new ApiError('validation_failed', 'Valid event kind and positive units are required.');
        }
        $date = (string) ($data['event_date'] ?? '');
        $tranches = DB::table('equity_tranches')->where('grant_id', $g->id)->whereNull('archived_at')->orderBy('vest_date')->get();
        $vested = $tranches->where('vest_date', '<=', $date)->where('status', '!=', 'forfeited')->sum(fn ($t) => (float) $t->units);
        $exercised = $tranches->sum(fn ($t) => (float) $t->units_exercised);
        if (in_array($kind, ['exercise'], true)) {
            if ($g->expiration_date && $date > $g->expiration_date) {
                throw ApiError::conflict('The grant expired on '.$g->expiration_date.'.');
            }
            if ((float) $units > $vested - $exercised + 1e-9) {
                throw ApiError::conflict('Exercise exceeds vested, unexercised units ('.round($vested - $exercised, 4).').');
            }
        }
        $fmv = isset($data['fmv']) ? Dec::norm($data['fmv'], 8) : null;
        $strike = Dec::norm($g->strike_price ?? '0', 8);
        $ordinary = null;
        if ($fmv !== null) {
            $ordinary = match (true) {
                $kind === 'exercise' && $g->grant_type === 'nso' => Dec::mul($units, Dec::sub($fmv, $strike)),
                in_array($kind, ['vest', 'settle'], true) && in_array($g->grant_type, ['rsu', 'psu', 'rsa'], true) => Dec::mul($units, $fmv),
                default => null,
            };
        }

        return DB::transaction(function () use ($ctx, $g, $kind, $units, $date, $data, $fmv, $ordinary, $tranches) {
            $id = (string) Str::ulid();
            $lotId = null;
            if (in_array($kind, ['exercise', 'settle', 'purchase'], true) && ! empty($data['account_id'])) {
                $acct = $ctx->constrain(DB::table('accounts'), 'ledger', 'write')->where('id', $data['account_id'])->first();
                if (! $acct) {
                    throw ApiError::notFound('Brokerage account not found.');
                }
                $instr = DB::table('instruments')->where('workspace_id', $g->workspace_id)->where('symbol', $g->symbol ?: Str::upper(Str::slug($g->company_name, '')))->value('id');
                if (! $instr) {
                    $instr = (string) Str::ulid();
                    DB::table('instruments')->insert(['id' => $instr, 'workspace_id' => $g->workspace_id, 'symbol' => $g->symbol ?: Str::upper(substr(Str::slug($g->company_name, ''), 0, 12)),
                        'name' => $g->company_name, 'kind' => $g->symbol ? 'equity' : 'private', 'created_at' => now(), 'updated_at' => now()]);
                }
                $withheld = Dec::norm($data['units_withheld'] ?? '0', 10);
                $netUnits = bcsub($units, $withheld, 10);
                // Basis: FMV at vest/exercise for RSU and NSO (income already in W-2); strike for ISO; price paid for common stock.
                $basisPerShare = in_array($g->grant_type, ['iso', 'common_stock'], true) ? Dec::norm($g->strike_price ?? '0', 8) : ($fmv ?? Dec::norm($g->strike_price ?? '0', 8));
                $lotId = (string) Str::ulid();
                DB::table('lots')->insert(['id' => $lotId, 'workspace_id' => $g->workspace_id, 'scope_id' => $acct->scope_id, 'account_id' => $acct->id, 'instrument_id' => $instr,
                    'acquired_on' => $date, 'quantity' => $netUnits, 'remaining_quantity' => $netUnits, 'cost_basis' => Dec::mul($netUnits, $basisPerShare),
                    'origin' => $kind === 'exercise' ? 'option_exercise' : ($kind === 'purchase' ? 'espp' : 'rsu_vest'), 'source' => 'equity_event', 'source_ref' => $id,
                    'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
            }
            DB::table('equity_events')->insert(['id' => $id, 'workspace_id' => $g->workspace_id, 'scope_id' => $g->scope_id, 'grant_id' => $g->id, 'kind' => $kind,
                'event_date' => $date, 'units' => $units, 'fmv' => $fmv, 'price' => isset($data['price']) ? Dec::norm($data['price'], 8) : null,
                'units_withheld' => isset($data['units_withheld']) ? Dec::norm($data['units_withheld'], 10) : null, 'tax_withheld' => isset($data['tax_withheld']) ? Dec::norm($data['tax_withheld']) : null,
                'proceeds' => isset($data['proceeds']) ? Dec::norm($data['proceeds']) : null, 'ordinary_income' => $ordinary, 'exercise_method' => $data['exercise_method'] ?? null,
                'lot_id' => $lotId, 'reconciliation' => 'pending', 'source' => 'manual', 'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
            if (in_array($kind, ['exercise', 'settle'], true)) {
                $left = $units;
                foreach ($tranches->where('vest_date', '<=', $date) as $t) {
                    $room = bcsub(Dec::norm($t->units, 10), Dec::norm($t->units_exercised, 10), 10);
                    if (bccomp($room, '0', 10) <= 0 || bccomp($left, '0', 10) <= 0) {
                        continue;
                    }
                    $take = bccomp($room, $left, 10) <= 0 ? $room : $left;
                    DB::table('equity_tranches')->where('id', $t->id)->update(['units_exercised' => bcadd(Dec::norm($t->units_exercised, 10), $take, 10), 'status' => 'vested']);
                    $left = bcsub($left, $take, 10);
                }
            } elseif ($kind === 'forfeit') {
                DB::table('equity_tranches')->where('grant_id', $g->id)->where('vest_date', '>', $date)->where('status', 'scheduled')->update(['status' => 'forfeited']);
            }
            Audit::log('equity.event_recorded', 'equity_grant', $g->id, ['kind' => $kind], scopeId: $g->scope_id);

            return $id;
        });
    }

    /** Match vest/exercise income to payroll before it counts as realized. */
    public function reconcile(AccessContext $ctx, int $year): array
    {
        $events = $ctx->constrain(DB::table('equity_events'), 'compensation', 'read')->whereNull('archived_at')->whereIn('kind', ['vest', 'settle', 'exercise'])
            ->whereBetween('event_date', ["{$year}-01-01", "{$year}-12-31"])->get();
        $out = [];
        foreach ($events as $e) {
            $grant = DB::table('equity_grants')->find($e->grant_id);
            $payroll = DB::table('payroll_snapshots')->where('person_id', $grant->person_id)->where('status', 'approved')
                ->whereBetween('pay_date', [date('Y-m-d', strtotime($e->event_date.' -10 days')), date('Y-m-d', strtotime($e->event_date.' +35 days'))])->get();
            $match = $payroll->first(function ($p) use ($e) {
                $cur = json_decode((string) $p->current, true) ?: [];
                $rsu = (float) ($cur['rsu_income'] ?? 0);

                return $e->ordinary_income !== null && abs($rsu - (float) $e->ordinary_income) <= max(1.0, 0.01 * (float) $e->ordinary_income);
            });
            $status = $match ? 'matched_payroll' : 'pending';
            DB::table('equity_events')->where('id', $e->id)->update(['reconciliation' => $status, 'payroll_snapshot_id' => $match?->id]);
            $out[] = ['event_id' => $e->id, 'kind' => $e->kind, 'date' => $e->event_date, 'ordinary_income' => $e->ordinary_income, 'status' => $status];
        }

        return ['year' => $year, 'events' => $out, 'unmatched' => count(array_filter($out, fn ($o) => $o['status'] === 'pending'))];
    }
}
