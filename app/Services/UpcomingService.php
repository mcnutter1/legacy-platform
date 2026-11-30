<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Things coming up that don't need anyone to act (those are action items): equity vests, paydays, scheduled loan
 * payments, guest stays and birthdays. Each source is read under its own domain.
 */
final class UpcomingService
{
    private const PAY_DAYS = ['weekly' => 7, 'biweekly' => 14];

    public function __construct(private readonly AccessContext $ctx) {}

    private function ordinal(int $n): string
    {
        return $n.(in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
    }

    public function items(int $days = 45, ?Carbon $today = null): array
    {
        $today ??= now()->startOfDay();
        $end = $today->copy()->addDays($days);
        $from = $today->toDateString();
        $to = $end->toDateString();
        $out = [];
        $add = function (string $kind, string $date, string $title, ?string $detail = null, ?string $amount = null, ?string $link = null) use (&$out) {
            $out[] = compact('kind', 'date', 'title', 'detail', 'amount', 'link');
        };

        if ($this->ctx->canAny('compensation')) {
            $grants = $this->ctx->constrain(DB::table('equity_grants'), 'compensation', 'read')->whereNull('archived_at')->whereIn('status', ['active'])->get()->keyBy('id');
            $tranches = DB::table('equity_tranches')->whereIn('grant_id', $grants->keys())->whereNull('archived_at')->where('status', 'scheduled')
                ->whereBetween('vest_date', [$from, $to])->orderBy('vest_date')->get();
            $prices = [];
            foreach ($tranches as $t) {
                $g = $grants[$t->grant_id];
                $prices[$g->id] ??= EquityService::sharePrice($this->ctx, $g)[0];
                $px = $prices[$g->id];
                $strike = $t->strike_price ?? $g->strike_price;
                $value = $px !== null ? max(0, $px - (float) ($strike ?? 0)) * (float) $t->units : null;
                $add('vest', substr((string) $t->vest_date, 0, 10), "{$g->company_name} ".(\App\Services\EquityService::TYPE_LABELS[$g->grant_type] ?? strtoupper($g->grant_type)).' vest',
                    rtrim(rtrim(number_format((float) $t->units, 4, '.', ','), '0'), '.').' units'.($t->condition && $t->condition !== 'time' ? ' · '.str_replace('_', ' ', $t->condition).' condition' : ''),
                    $value !== null ? Dec::round((string) $value, 2) : null, "employment/grants/{$g->id}");
            }
            foreach ($this->ctx->constrain(DB::table('employments'), 'compensation', 'read')->whereNull('archived_at')->whereNull('end_on')->get() as $e) {
                $step = self::PAY_DAYS[$e->pay_frequency] ?? null;
                $last = DB::table('payroll_snapshots')->where('employment_id', $e->id)->whereNull('archived_at')->where('run_kind', 'regular')->orderByDesc('pay_date')->first(['pay_date', 'net']);
                if (! $last) {
                    continue;
                }
                $next = Carbon::parse($last->pay_date);
                if ($step) {
                    while ($next->lt($today)) {
                        $next->addDays($step);
                    }
                } elseif (in_array($e->pay_frequency, ['semimonthly', 'monthly'], true)) {
                    $next = $e->pay_frequency === 'monthly' ? $next->copy()->addMonthNoOverflow() : ($next->day < 15 ? $next->copy()->endOfMonth() : $next->copy()->addMonthNoOverflow()->day(15));
                    if ($next->lt($today)) {
                        continue;
                    }
                } else {
                    continue;
                }
                if ($next->lte($end)) {
                    $add('payday', $next->toDateString(), "Payday · {$e->employer_name}", 'Expected from the pay schedule', $last->net !== null ? Dec::round(Dec::norm($last->net), 2) : null, "employment/{$e->id}");
                }
            }
        }
        if ($this->ctx->canAny('debt')) {
            foreach ($this->ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->where('status', 'active')
                ->where(fn ($q) => $q->where('payment_frequency', 'monthly')->orWhereNull('payment_frequency'))
                ->where(fn ($q) => $q->whereNotNull('payment_amount')->orWhereNotNull('payment_day'))
                ->where(fn ($q) => $q->whereNotNull('first_payment_on')->orWhereNotNull('payment_day')->orWhere('kind', 'mortgage'))->get() as $l) {
                // Learned from bank payments first, then the loan's schedule; mortgages without either are assumed due the 1st.
                $assumed = ! $l->payment_day && ! $l->first_payment_on;
                $day = $l->payment_day ? (int) $l->payment_day : ($assumed ? 1 : (int) substr((string) $l->first_payment_on, 8, 2));
                $next = $today->copy()->day(min($day, $today->daysInMonth));
                if ($next->lt($today)) {
                    $next = $today->copy()->addMonthNoOverflow()->startOfMonth();
                    $next->day(min($day, $next->daysInMonth));
                }
                // Already paid ahead of this due date (e.g. a few days early): the next one is a month later.
                if (DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')
                    ->whereBetween('paid_on', [$next->copy()->subDays(15)->toDateString(), $today->toDateString()])->exists()) {
                    $next = $next->copy()->startOfMonth()->addMonthNoOverflow();
                    $next->day(min($day, $next->daysInMonth));
                }
                $last = DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')->orderByDesc('paid_on')->first(['total', 'paid_on']);
                // Loans paid in more than one installment a month (e.g. a HELOC with a fixed-rate portion) show the month's total.
                $amount = $last ? Dec::norm((string) DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')
                    ->where('paid_on', '>', Carbon::parse($last->paid_on)->subDays(28)->toDateString())->sum('total'))
                    : Dec::add(Dec::norm($l->payment_amount), Dec::norm($l->escrow_amount ?? '0'));
                $how = $l->payment_day ? " · usually paid around the {$this->ordinal($day)}" : ($assumed ? ' · assumed due the 1st' : '');
                if ($next->lte($today->copy()->addDays(14))) {
                    $add('payment', $next->toDateString(), "{$l->name} payment", ($l->payee ?: $l->lender).$how.($last ? ' · last paid '.Carbon::parse($last->paid_on)->format('M j') : ''), Dec::round($amount, 2), "debts/{$l->id}");
                }
            }
        }
        if ($this->ctx->canAny('real_estate')) {
            $props = $this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->pluck('name', 'id');
            foreach (DB::table('property_stays')->whereIn('property_id', $props->keys())->whereNull('archived_at')->where('cancelled', false)
                ->whereBetween('check_in', [$from, $to])->orderBy('check_in')->limit(10)->get() as $s) {
                $nights = Carbon::parse($s->check_in)->diffInDays(Carbon::parse($s->check_out));
                $what = ['guest' => 'Guest stay', 'personal' => 'Family stay', 'family_free' => 'Family stay', 'family_fair_rent' => 'Family stay (rent)', 'family_main_home' => 'Family tenant', 'below_fair_rent' => 'Discounted stay', 'owner_maintenance' => 'Maintenance', 'blocked' => 'Blocked'][$s->kind] ?? 'Stay';
                $add('stay', substr((string) $s->check_in, 0, 10), "{$what} · {$props[$s->property_id]}", (int) $nights.' night'.($nights == 1 ? '' : 's').($s->channel ? " · {$s->channel}" : ''),
                    $s->kind === 'guest' && $s->payout !== null ? Dec::round(Dec::norm($s->payout), 2) : null, "real-estate/{$s->property_id}");
            }
            $escrowed = $this->ctx->canAny('debt') ? $this->ctx->constrain(DB::table('liabilities'), 'debt')->whereNull('archived_at')->where('status', 'active')
                ->where('collateral_type', 'property')->where('escrow_amount', '>', 0)->get(['collateral_id', 'payee', 'lender'])->keyBy('collateral_id') : collect();
            foreach (DB::table('property_tax_installments')->whereIn('property_id', $props->keys())->whereNull('archived_at')->whereIn('status', ['projected', 'billed'])
                ->whereNull('bank_paid_on')->whereIn('property_id', $escrowed->keys())->whereBetween('due_on', [$from, $to])->orderBy('due_on')->get() as $i) {
                $e = $escrowed[$i->property_id];
                $add('payment', substr((string) $i->due_on, 0, 10), "Property tax {$i->tax_year} Q{$i->quarter} · {$props[$i->property_id]}",
                    'Paid from escrow by '.($e->payee ?: $e->lender),
                    Dec::round(Dec::norm($i->amount), 2), "real-estate/{$i->property_id}?tab=taxes");
            }
        }
        if ($this->ctx->canAny('household')) {
            foreach ($this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->whereNull('death_date')->whereNotNull('birth_date')->get(['id', 'display_name', 'birth_date']) as $p) {
                $b = Carbon::parse($p->birth_date);
                $next = $b->copy()->year($today->year);
                if ($next->lt($today)) {
                    $next->addYear();
                }
                if ($next->lte($today->copy()->addDays(30))) {
                    $first = strtok((string) $p->display_name, ' ');
                    $add('birthday', $next->toDateString(), "{$first}'s birthday", 'Turns '.($next->year - $b->year), null, "family/people/{$p->id}");
                }
            }
        }
        usort($out, fn ($a, $b) => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);

        return array_slice($out, 0, 30);
    }
}
