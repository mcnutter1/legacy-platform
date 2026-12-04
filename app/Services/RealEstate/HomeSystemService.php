<?php

namespace App\Services\RealEstate;

use App\Resources\Taxonomy;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The home inventory: each system's age against its expected life, warranty cover, service schedule and history
 * (what warranties paid and what came out of pocket), and what it would cost to replace today, totalled by the
 * homeowners coverage it falls under and compared with the policy limits on file.
 *
 * Replacement cost is the record's own figure (a quote, receipt, appraisal, owner or AI-researched estimate) when it
 * has one; otherwise the price paid indexed forward; otherwise a catalog estimate: the kind's national installed-price band for its quality tier, indexed from
 * the catalog's price year at HOME_SYSTEM_INFLATION a year. Actual cash value depreciates that straight-line over the
 * expected life to a 10% floor. Both are planning estimates, not quotes or insurance valuations.
 */
final class HomeSystemService
{
    public const INFLATION = '0.03';

    private const ACV_FLOOR = '0.10';

    public const ACTIVE = ['in_service', 'needs_repair'];

    /** Paid by someone else: a service with no out-of-pocket figure cost the family nothing. */
    private const COVERED_PAYERS = ['warranty', 'home_warranty', 'insurance', 'no_charge'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** Money as presented: cents. */
    private static function c(mixed $v): string
    {
        return Dec::round(Dec::norm($v), 2);
    }

    private static function sum(string ...$v): string
    {
        return self::c(Dec::add('0', ...$v));
    }

    /** Catalog replacement estimate for a kind and tier in a given year; null when the kind has no price band. */
    public static function estimate(string $kind, ?string $tier, int $year): ?array
    {
        $band = Taxonomy::homeSystem($kind)['cost'] ?? null;
        if (! $band) {
            return null;
        }
        $base = (string) $band[['standard' => 0, 'premium' => 1, 'luxury' => 2][$tier ?? 'standard'] ?? 0];
        $factor = '1';
        for ($y = Taxonomy::HOME_SYSTEM_PRICE_YEAR; $y < $year; $y++) {
            $factor = Dec::mul($factor, Dec::add('1', self::INFLATION), 8);
        }
        $value = self::c(round((float) Dec::mul($base, $factor, 8), -1));

        return ['value' => $value, 'low' => self::c(round((float) Dec::mul($value, '0.8'), -1)), 'high' => self::c(round((float) Dec::mul($value, '1.25'), -1)),
            'method' => 'catalog_estimate', 'as_of' => "{$year}-01-01", 'source' => 'catalog',
            'basis' => ucfirst($tier ?? 'standard').' tier, national installed price ('.Taxonomy::HOME_SYSTEM_PRICE_YEAR.' $'.number_format((float) $base)
                .($year > Taxonomy::HOME_SYSTEM_PRICE_YEAR ? ', indexed '.($year - Taxonomy::HOME_SYSTEM_PRICE_YEAR).' yr at 3%' : '').')'];
    }

    /** Everything about one property's systems, for the Systems & fixtures tab and the MCP connector. */
    public function inventory(string $propertyId): array
    {
        $p = $this->ctx->constrain(DB::table('properties'), 'real_estate')->whereNull('archived_at')->where('id', $propertyId)->first() ?? throw ApiError::notFound();
        $systems = $this->systems([$p->id]);
        $rows = $systems->map(fn ($s) => $this->describe($s))->values();
        $active = $rows->filter(fn ($r) => in_array($r['status'], self::ACTIVE, true));
        $byClass = [];
        foreach (array_keys(Taxonomy::COVERAGE_CLASSES) as $class) {
            $in = $active->where('coverage_class', $class);
            $byClass[$class] = ['label' => Taxonomy::COVERAGE_CLASSES[$class], 'count' => $in->count(),
                'replacement' => self::sum(...$in->pluck('replacement.value')->filter()->all()), 'acv' => self::sum(...$in->pluck('acv')->filter()->all()),
                'unpriced' => $in->filter(fn ($r) => $r['replacement'] === null)->count()];
        }
        $present = $active->pluck('kind')->unique()->all();
        $missing = [];
        foreach (Taxonomy::homeSystemExpected($p->kind) as $label => $kinds) {
            if (! array_intersect($kinds, $present)) {
                $missing[] = ['label' => $label, 'kinds' => $kinds];
            }
        }

        return [
            'property' => ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'year_built' => $p->year_built ?? null],
            'systems' => $rows->all(),
            'summary' => [
                'count' => $active->count(), 'retired' => $rows->count() - $active->count(), 'needs_repair' => $active->where('status', 'needs_repair')->count(),
                'under_warranty' => $active->filter(fn ($r) => $r['warranty']['status'] !== 'none')->count(),
                'service_due' => $active->filter(fn ($r) => in_array($r['service']['status'], ['due', 'overdue'], true))->count(),
                'end_of_life' => $active->filter(fn ($r) => in_array($r['life']['status'] ?? null, ['plan', 'past'], true))->count(),
                'service_cost' => self::sum(...$rows->pluck('service.total_cost')->all()), 'out_of_pocket' => self::sum(...$rows->pluck('service.out_of_pocket')->all()),
                'covered_by_others' => self::sum(...$rows->pluck('service.covered')->all()),
                'replacement' => self::sum(...array_column($byClass, 'replacement')), 'by_class' => $byClass,
            ],
            'missing' => $missing,
            'contents' => $contents = (new HomeContents($this->ctx))->byProperty([$p->id])[$p->id] ?? null,
            'coverage' => $this->coverage($p->id, $byClass, $contents['total'] ?? null),
            'categories' => Taxonomy::HOME_SYSTEM_CATEGORIES,
            'note' => 'Replacement costs without a quote, receipt or researched figure are catalog estimates (national installed prices by quality tier), not quotes. '
                .'Built-in systems fall under the dwelling limit; freestanding appliances under personal property, together with belongings recorded in Assets as stored here.',
        ];
    }

    /** Replacement cost of in-service systems by property and coverage class (visible rows only). */
    public function classTotals(array $propertyIds): array
    {
        $out = [];
        foreach ($this->systems($propertyIds)->whereIn('status', self::ACTIVE) as $s) {
            $value = $this->replacement($s)['value'] ?? null;
            if ($value !== null && $s->coverage_class) {
                $out[$s->property_id][$s->coverage_class] = Dec::add($out[$s->property_id][$s->coverage_class] ?? '0', $value);
            }
        }

        return $out;
    }

    /** In-service systems by property and coverage class with their replacement cost, largest first (visible rows only). */
    public function classItems(array $propertyIds): array
    {
        $out = [];
        foreach ($this->systems($propertyIds)->whereIn('status', self::ACTIVE) as $s) {
            if ($s->coverage_class) {
                $r = $this->replacement($s);
                $out[$s->property_id][$s->coverage_class][] = ['id' => $s->id, 'name' => $s->name, 'kind' => $s->kind, 'value' => $r['value'] ?? null,
                    'basis' => $r ? ($r['source'] === 'catalog' ? 'catalog estimate' : ($r['source'] === 'record' ? 'recorded replacement cost' : 'indexed purchase cost')) : null];
            }
        }
        foreach ($out as &$classes) {
            foreach ($classes as &$items) {
                usort($items, fn ($a, $b) => Dec::cmp($b['value'] ?? '0', $a['value'] ?? '0'));
            }
            unset($items);
        }

        return $out;
    }

    /**
     * Action items: needs repair, service due, warranty ending, approaching end of life, and one "complete the
     * inventory" item per home. Each is [key, kind, title, due, subject, record, extra] for ActionItemService.
     */
    public function actionItems(): array
    {
        if (! $this->ctx->canAny('real_estate')) {
            return [];
        }
        $today = now()->startOfDay();
        $props = $this->ctx->constrain(DB::table('properties'), 'real_estate')->whereNull('archived_at')->where('status', 'owned')->get(['id', 'name', 'scope_id', 'edit_version'])->keyBy('id');
        $items = [];
        $rec = fn (string $type, object $r) => ['type' => $type, 'id' => $r->id, 'version' => (int) $r->edit_version, 'scope_id' => $r->scope_id];
        $byProperty = [];
        foreach ($this->systems($props->keys()->all())->whereIn('status', self::ACTIVE) as $s) {
            $p = $props[$s->property_id];
            $d = $this->describe($s);
            $subject = ['type' => 'property', 'id' => $p->id, 'label' => $p->name];
            $link = "real-estate/{$p->id}?tab=systems&system={$s->id}";
            $what = "{$s->name} — {$p->name}";
            if ($s->status === 'needs_repair') {
                $items[] = ["system_repair:{$s->id}", 'system_repair', "Needs repair: {$what}", null, $subject, $rec('home_systems', $s),
                    ['detail' => $d['warranty']['status'] !== 'none' ? 'Under warranty until '.($d['warranty']['until'] ? Carbon::parse($d['warranty']['until'])->toFormattedDateString() : 'further notice').' — call '.$d['warranty']['provider'] : 'Log the repair when it is done',
                        'urgency_override' => 'now']];
            }
            $next = $d['service']['next_on'];
            if ($next && $next <= $today->copy()->addDays(60)->toDateString()) {
                $items[] = ["system_service:{$s->id}", 'system_service', ($next < $today->toDateString() ? 'Service overdue: ' : 'Service due: ').$what, $next, $subject, $rec('home_systems', $s),
                    ['detail' => $d['service']['task'] ?? 'Scheduled service', 'context' => ['system_name' => $s->name, 'task' => $d['service']['task']]]];
            }
            foreach ($d['warranties'] as $w) {
                if ($w['ends_on'] && $w['ends_on'] >= $today->toDateString() && $w['ends_on'] <= $today->copy()->addDays(60)->toDateString()) {
                    $items[] = ["system_warranty:{$w['id']}", 'system_warranty', "Warranty ends: {$what}", $w['ends_on'], $subject,
                        ['type' => 'home_system_warranties', 'id' => $w['id'], 'version' => $w['edit_version'], 'scope_id' => $s->scope_id],
                        ['detail' => trim(ucfirst(str_replace('_', ' ', (string) ($w['coverage'] ?? $w['kind'])))." warranty from {$w['provider']}. Have anything wrong looked at while it is covered."), 'link' => $link]];
                }
            }
            $eol = $d['life']['end_on'] ?? null;
            if ($eol && $eol <= $today->copy()->addYear()->toDateString()) {
                $items[] = ["system_eol:{$s->id}", 'system_end_of_life', ($eol < $today->toDateString() ? 'Past expected life: ' : 'Plan replacement: ').$what, $eol, $subject, $rec('home_systems', $s),
                    ['detail' => "{$d['age_years']} years old; typical life {$d['life']['low']}–{$d['life']['high']} years. Budget for the replacement and watch for signs of failure.",
                        'amount' => $d['replacement']['value'] ?? null, 'link' => $link, 'urgency_override' => 'soon']];
            }
            $byProperty[$p->id]['undated'] = ($byProperty[$p->id]['undated'] ?? 0) + ($s->installed_on ? 0 : 1);
            $byProperty[$p->id]['unserviced'] = ($byProperty[$p->id]['unserviced'] ?? 0) + ($d['service']['status'] === 'no_history' ? 1 : 0);
        }
        foreach ($byProperty as $pid => $n) {
            if ($n['undated'] + $n['unserviced'] === 0) {
                continue;
            }
            $p = $props[$pid];
            $parts = array_filter([$n['undated'] ? "{$n['undated']} need an install date" : null, $n['unserviced'] ? "{$n['unserviced']} have no service on record" : null]);
            $items[] = ["system_info:{$pid}", 'system_info', "Complete the home inventory: {$p->name}", null, ['type' => 'property', 'id' => $pid, 'label' => $p->name], $rec('properties', $p),
                ['detail' => implode(' · ', $parts).'. Install dates drive the end-of-life plan; a first service record starts the schedule.', 'link' => "real-estate/{$pid}?tab=systems"]];
        }

        return $items;
    }

    private function systems(array $propertyIds): Collection
    {
        if (! $propertyIds) {
            return collect();
        }
        $systems = $this->ctx->constrain(DB::table('home_systems'), 'real_estate')->whereNull('archived_at')->whereIn('property_id', $propertyIds)->orderBy('name')->get();
        $ids = $systems->pluck('id');
        $this->warranties = $this->ctx->constrain(DB::table('home_system_warranties'), 'real_estate')->whereNull('archived_at')->whereIn('system_id', $ids)
            ->orderBy('starts_on')->get()->groupBy('system_id');
        $this->services = $this->ctx->constrain(DB::table('home_system_services'), 'real_estate')->whereNull('archived_at')->whereIn('system_id', $ids)
            ->orderByDesc('service_on')->get()->groupBy('system_id');

        return $systems;
    }

    private Collection $warranties;

    private Collection $services;

    private function describe(object $s): array
    {
        $c = Taxonomy::homeSystem($s->kind);
        $today = now()->toDateString();
        $age = $s->installed_on ? round(Carbon::parse($s->installed_on)->diffInDays(now()) / 365.25, 1) : null;
        $life = null;
        if ($s->expected_life_years !== null || $c['life']) {
            [$lo, $hi] = $c['life'] ?? [null, null];
            $expected = $s->expected_life_years !== null ? (float) $s->expected_life_years : ($lo + $hi) / 2;
            $end = $s->installed_on ? Carbon::parse($s->installed_on)->addMonths((int) round($expected * 12))->toDateString() : null;
            $status = $age === null ? 'unknown' : ($age > $expected ? 'past' : ($age >= $expected - 2 || ($lo !== null && $age >= $lo) ? 'plan' : 'ok'));
            $life = ['low' => $lo ?? $expected, 'high' => $hi ?? $expected, 'expected' => $expected, 'source' => $s->expected_life_years !== null ? 'record' : 'catalog',
                'end_on' => $end, 'used_pct' => $age === null ? null : (int) min(150, round($age / max(0.1, $expected) * 100)), 'status' => $status];
        }

        $warranties = ($this->warranties[$s->id] ?? collect())->map(fn ($w) => ['id' => $w->id, 'edit_version' => (int) $w->edit_version, 'kind' => $w->kind, 'coverage' => $w->coverage,
            'covers' => $w->covers, 'provider' => $w->provider, 'starts_on' => $w->starts_on, 'ends_on' => $w->ends_on, 'document_id' => $w->document_id,
            'status' => $w->starts_on > $today ? 'future' : ($w->ends_on === null ? 'lifetime' : ($w->ends_on < $today ? 'expired' : 'active'))])->values()->all();
        $live = array_values(array_filter($warranties, fn ($w) => in_array($w['status'], ['active', 'lifetime'], true)));
        $lifetime = array_filter($live, fn ($w) => $w['status'] === 'lifetime');
        usort($live, fn ($a, $b) => strcmp((string) $b['ends_on'], (string) $a['ends_on']));
        $warranty = ['status' => $live ? ($lifetime ? 'lifetime' : 'active') : 'none', 'until' => $lifetime ? null : ($live[0]['ends_on'] ?? null),
            'provider' => $live[0]['provider'] ?? null, 'count' => count($warranties)];

        $svc = $this->services[$s->id] ?? collect();
        $interval = $s->service_interval_months ?? $c['service_months'] ?? null;
        $last = $svc->first();
        $explicit = $svc->pluck('next_due_on')->filter()->sort()->last();
        $nextOn = $explicit && (! $last || $explicit >= $last->service_on) ? $explicit
            : ($last && $interval ? Carbon::parse($last->service_on)->addMonths($interval)->toDateString() : null);
        $serviceStatus = $nextOn ? ($nextOn < $today ? 'overdue' : ($nextOn <= now()->addDays(30)->toDateString() ? 'due' : 'scheduled')) : ($interval ? 'no_history' : 'none');
        $oop = fn ($x) => $x->out_of_pocket !== null ? self::c($x->out_of_pocket) : (in_array($x->paid_by, self::COVERED_PAYERS, true) ? '0.00' : self::c($x->cost ?? '0'));
        $total = self::sum(...$svc->map(fn ($x) => self::c($x->cost ?? '0'))->all());
        $outOfPocket = self::sum(...$svc->map($oop)->all());

        $replacement = $this->replacement($s);
        $acv = null;
        if ($replacement && $age !== null && $life) {
            $remaining = max((float) self::ACV_FLOOR, 1 - $age / max(0.1, $life['expected']));
            $acv = self::c(round((float) $replacement['value'] * $remaining, -1));
        }

        return [
            'id' => $s->id, 'edit_version' => (int) $s->edit_version, 'scope_id' => $s->scope_id, 'name' => $s->name, 'kind' => $s->kind, 'category' => $s->category,
            'location' => $s->location, 'manufacturer' => $s->manufacturer, 'model' => $s->model, 'capacity' => $s->capacity, 'fuel' => $s->fuel, 'origin' => $s->origin,
            'installed_on' => $s->installed_on, 'install_date_estimated' => (bool) $s->install_date_estimated, 'improvement_id' => $s->improvement_id, 'replaces_id' => $s->replaces_id,
            'quality_tier' => $s->quality_tier, 'coverage_class' => $s->coverage_class, 'installation' => $s->installation ?? null, 'condition' => $s->condition, 'status' => $s->status, 'removed_on' => $s->removed_on,
            'purchase_cost' => $s->purchase_cost !== null ? self::c($s->purchase_cost) : null, 'age_years' => $age, 'life' => $life,
            'warranty' => $warranty, 'warranties' => $warranties,
            'service' => ['status' => $serviceStatus, 'interval_months' => $interval, 'task' => $c['service_task'] ?? null, 'next_on' => $nextOn, 'count' => $svc->count(),
                'last_on' => $last?->service_on, 'last_summary' => $last?->summary, 'total_cost' => $total, 'out_of_pocket' => $outOfPocket, 'covered' => self::c(Dec::sub($total, $outOfPocket)),
                'history' => $svc->take(10)->map(fn ($x) => ['id' => $x->id, 'service_on' => $x->service_on, 'kind' => $x->kind, 'summary' => $x->summary, 'parts' => $x->parts,
                    'cost' => $x->cost !== null ? self::c($x->cost) : null, 'paid_by' => $x->paid_by, 'out_of_pocket' => $oop($x)])->values()->all()],
            'replacement' => $replacement, 'acv' => $acv,
        ];
    }

    private function replacement(object $s): ?array
    {
        if ($s->replacement_cost !== null) {
            return ['value' => self::c($s->replacement_cost), 'low' => null, 'high' => null, 'method' => $s->replacement_cost_method ?? 'owner',
                'as_of' => $s->replacement_cost_as_of, 'source' => 'record', 'basis' => null];
        }
        $year = (int) now()->year;
        if ($s->purchase_cost !== null && $s->installed_on && Dec::cmp(self::c($s->purchase_cost), '0') > 0) {
            return self::indexed(self::c($s->purchase_cost), (int) substr((string) $s->installed_on, 0, 4), $year);
        }

        return self::estimate($s->kind, $s->quality_tier, $year);
    }

    /** What was paid, carried forward to today's prices: the best guide for custom or one-off work. */
    public static function indexed(string $cost, int $fromYear, int $year): array
    {
        $factor = '1';
        for ($y = $fromYear; $y < $year; $y++) {
            $factor = Dec::mul($factor, Dec::add('1', self::INFLATION), 8);
        }
        $value = self::c(round((float) Dec::mul($cost, $factor, 8), -1));

        return ['value' => $value, 'low' => self::c(round((float) Dec::mul($value, '0.85'), -1)), 'high' => self::c(round((float) Dec::mul($value, '1.3'), -1)),
            'method' => 'indexed_purchase', 'as_of' => "{$year}-01-01", 'source' => 'estimate',
            'basis' => 'Paid $'.number_format((float) $cost)." in {$fromYear}".($year > $fromYear ? ', indexed '.($year - $fromYear).' yr at 3%' : '')];
    }

    /** Homeowners limits on file for the home, set against the inventory's replacement cost by coverage class. */
    private function coverage(string $propertyId, array $byClass, ?string $belongings = null): ?array
    {
        if (! $this->ctx->canAny('insurance')) {
            return null;
        }
        $today = now()->toDateString();
        $policies = $this->ctx->constrain(DB::table('insurance_policies'), 'insurance')->whereNull('archived_at')->where('status', 'active')->where('kind', 'homeowners')
            ->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $today))->pluck('name', 'id');
        $lines = $policies->isEmpty() ? collect() : $this->ctx->constrain(DB::table('policy_coverages'), 'insurance')->whereNull('archived_at')->whereIn('policy_id', $policies->keys())
            ->whereIn('line_kind', ['coverage', 'endorsement'])->get();
        $covering = $lines->where('subject_type', 'property')->where('subject_id', $propertyId)->pluck('policy_id')->unique();
        $lines = $lines->whereIn('policy_id', $covering)->filter(fn ($l) => $l->subject_id === null || $l->subject_id === $propertyId);
        $limit = function (string $re, ?string $not = null) use ($lines) {
            return $lines->filter(fn ($l) => $l->limit_amount !== null && preg_match($re.'i', $l->coverage) && (! $not || ! preg_match($not.'i', $l->coverage)))
                ->map(fn ($l) => self::c($l->limit_amount))->sort(fn ($a, $b) => Dec::cmp($b, $a))->first();
        };
        $out = ['policies' => $policies->only($covering->all())->map(fn ($n, $id) => ['id' => $id, 'name' => $n])->values()->all(), 'classes' => []];
        foreach (['dwelling' => ['/dwelling|coverage a\b/', null], 'other_structures' => ['/other structures|coverage b\b/', null],
            'personal_property' => ['/personal property|contents|coverage c\b/', '/replacement cost|scheduled/']] as $class => [$re, $not]) {
            $lim = $limit($re, $not);
            $inv = $byClass[$class]['replacement'];
            $extra = [];
            if ($class === 'personal_property' && $belongings !== null) {
                // Belongings stored at the home (Assets › Stored at) sit under the same limit as freestanding appliances.
                $extra = ['appliances' => $inv, 'belongings' => $belongings];
                $inv = self::sum($inv, $belongings);
            }
            $out['classes'][$class] = ['limit' => $lim, 'inventory' => $inv, 'share_pct' => $lim && Dec::cmp($lim, '0') > 0 ? (int) round((float) $inv / (float) $lim * 100) : null] + $extra;
        }
        $out['equipment_breakdown'] = $lines->contains(fn ($l) => preg_match('/equipment breakdown/i', $l->coverage));

        return $out;
    }
}
