<?php

namespace App\Services;

use App\Services\RealEstate\HomeContents;
use App\Services\RealEstate\HomeSystemService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What one policy protects, set against what is on record: for each insured home its dwelling, other structures,
 * contents, sub-limits, loss of use and liability limits next to the home inventory and the belongings stored there;
 * for each insured vehicle, boat or valuable its value limit next to today's value; for an umbrella its limit next to
 * net worth and the underlying liability limits. Recorded figures are a floor (anything not recorded still counts).
 */
final class PolicyProtection
{
    /** Typical HO-3 theft sub-limit for unscheduled jewelry and watches when the declarations don't list one. */
    private const JEWELRY_SUBLIMIT = '1500';

    private Collection $lines;

    public function __construct(private readonly AccessContext $ctx) {}

    public function build(string $policyId): array
    {
        $p = $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('id', $policyId)->first() ?? throw ApiError::notFound();
        $this->lines = DB::table('policy_coverages')->where('policy_id', $p->id)->whereNull('archived_at')->whereIn('line_kind', ['coverage', 'endorsement'])->get();
        $propIds = $this->lines->where('subject_type', 'property')->pluck('subject_id')->filter()->unique()->values()->all();
        $assetIds = $this->lines->whereIn('subject_type', ['asset', 'vehicle'])->pluck('subject_id')->filter()->unique()->values()->all();

        $props = $propIds && $this->ctx->canAny('real_estate') ? $this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')
            ->whereIn('id', $propIds)->orderBy('name')->get() : collect();
        $assets = $assetIds && $this->ctx->canAny('assets') ? $this->ctx->constrain(DB::table('assets'), 'assets', 'read')->whereNull('archived_at')
            ->whereIn('id', $assetIds)->orderBy('name')->get() : collect();

        $subjects = [];
        if ($props->isNotEmpty()) {
            $systems = (new HomeSystemService($this->ctx))->classItems($props->pluck('id')->all());
            $contents = (new HomeContents($this->ctx))->byProperty($props->pluck('id')->all());
            foreach ($props as $prop) {
                $subjects[] = $this->home($p, $prop, $systems[$prop->id] ?? [], $contents[$prop->id] ?? null);
            }
        }
        foreach ($assets as $a) {
            $subjects[] = $this->item($a);
        }
        $liability = $p->kind === 'umbrella' ? $this->umbrella($p) : null;

        return ['policy_id' => $p->id, 'kind' => $p->kind, 'subjects' => $subjects, 'liability' => $liability,
            'hidden' => count($propIds) - $props->count() + count($assetIds) - $assets->count(),
            'note' => 'Recorded figures are a floor: built-in systems are only part of what a rebuild costs, and belongings not recorded in Assets still count against the contents limit. '
                .'Catalog estimates are national installed prices, not quotes. Confirm limits against the declarations page.'];
    }

    private function home(object $p, object $prop, array $systems, ?array $contents): array
    {
        $own = $this->linesFor('property', $prop->id);
        $dwellingLimit = $this->limit($own, '/dwelling|coverage a\b|building property|^building/', '/other|replacement/');
        $rows = [];

        $dwelling = $systems['dwelling'] ?? [];
        $sys = self::total($dwelling);
        $ext = $own->first(fn ($l) => preg_match('/extended replacement|guaranteed replacement|additional (insurance|amount)/i', $l->coverage));
        $rows[] = $this->row('dwelling', $p->kind === 'flood' ? 'Building' : 'Dwelling (Coverage A)', $dwellingLimit, $sys, 'Built-in systems recorded',
            self::items($dwelling, fn ($i) => "real-estate/{$prop->id}?tab=systems&system={$i['id']}"), share: false,
            note: trim(($ext ? "Plus {$ext->coverage}".($ext->limit_amount ? ' up to $'.number_format((float) $ext->limit_amount) : '').'. ' : '')
                .'Systems are part of the rebuild; the limit should cover reconstructing the whole house at today\'s building costs.'));

        if ($p->kind !== 'flood') {
            $other = $systems['other_structures'] ?? [];
            $rows[] = $this->row('other_structures', 'Other structures (Coverage B)', $this->limit($own, '/other structures|coverage b\b/'), self::total($other),
                'Detached structures and yard equipment recorded', self::items($other, fn ($i) => "real-estate/{$prop->id}?tab=systems&system={$i['id']}"), tight: 75);
        }

        $appliances = $systems['personal_property'] ?? [];
        $belongings = $contents['items'] ?? [];
        $contentsItems = [...self::items($appliances, fn ($i) => "real-estate/{$prop->id}?tab=systems&system={$i['id']}", 'Appliance'),
            ...array_map(fn ($i) => ['name' => $i['name'], 'value' => $i['value'], 'basis' => $i['basis'], 'link' => "assets/{$i['id']}",
                'tag' => $i['scheduled'] ? 'Scheduled' : ucfirst(str_replace('_', ' ', $i['kind']))], $belongings)];
        usort($contentsItems, fn ($a, $b) => Dec::cmp($b['value'] ?? '0', $a['value'] ?? '0'));
        $unvalued = ($contents['unvalued'] ?? 0) + count(array_filter($appliances, fn ($i) => $i['value'] === null));
        $rows[] = $this->row('contents', $p->kind === 'flood' ? 'Contents' : 'Personal property (Coverage C)',
            $this->limit($own, '/personal property|contents|coverage c\b/', '/replacement cost|scheduled|special/'),
            Dec::add(self::total($appliances), $contents['total'] ?? '0'), 'Appliances and belongings recorded', $contentsItems, tight: 50,
            note: ($unvalued ? "{$unvalued} item".($unvalued === 1 ? ' has' : 's have').' no value yet. ' : '')
                .($own->contains(fn ($l) => preg_match('/personal property replacement|replacement cost.*(contents|personal)|contents replacement/i', $l->coverage))
                    ? 'Contents are settled at replacement cost.' : 'No contents replacement-cost line is recorded; without it claims settle at depreciated value.')
                .' Furniture, clothing and electronics not recorded in Assets count against this limit too.');

        if ($p->kind !== 'flood') {
            // Unscheduled jewelry sits under a small theft sub-limit no matter how high Coverage C is.
            $jewels = array_values(array_filter($belongings, fn ($i) => $i['kind'] === 'jewelry' && ! $i['scheduled']));
            if ($jewels) {
                $sub = $this->limit($own, '/jewel|watch|valuables|special limit/');
                $exposure = self::total($jewels);
                $limit = $sub ?? self::JEWELRY_SUBLIMIT;
                $rows[] = $this->row('jewelry', 'Jewelry & watches (theft sub-limit)', $limit, $exposure, 'Unscheduled jewelry stored here',
                    array_map(fn ($i) => ['name' => $i['name'], 'value' => $i['value'], 'basis' => $i['basis'], 'link' => "assets/{$i['id']}", 'tag' => 'Not scheduled'], $jewels), tight: 100,
                    note: ($sub ? '' : 'No jewelry sub-limit is recorded; $'.number_format((float) self::JEWELRY_SUBLIMIT).' is the common HO-3 theft limit. ')
                        .'Scheduling an item on a valuables policy or rider covers loss and mysterious disappearance at the appraised value.', estimated: $sub === null);
            }

            $lou = $this->limit($own, '/loss of use|additional living|fair rental/');
            $rows[] = $this->row('loss_of_use', 'Loss of use (Coverage D)', $lou, null, null, [],
                note: $lou && $dwellingLimit && Dec::cmp($dwellingLimit, '0') > 0 ? round((float) $lou / (float) $dwellingLimit * 100).'% of the dwelling limit, for living elsewhere while the home is repaired.' : 'Living expenses while the home is repaired.');
            $liab = $this->limit($own, '/liabil/', '/umbrella|excess|fungi|mold/');
            $umbrella = $this->umbrellaPolicy();
            $rows[] = $this->row('liability', 'Personal liability (Coverage E)', $liab, null, null, [],
                note: $umbrella ? "The umbrella ({$umbrella->name}) sits above this limit." : 'No umbrella policy is on file above this limit.',
                links: $umbrella ? [['name' => $umbrella->name, 'link' => "insurance/{$umbrella->id}"]] : []);
        }

        [$value, $method, $asOf] = app(NetWorthService::class)->valuation('property', $prop->id, now()->toDateString());
        $refs = array_values(array_filter([
            $value !== null ? ['label' => 'Market value (incl. land)', 'value' => Dec::round($value, 2), 'as_of' => $asOf] : null,
            $prop->building_value !== null ? ['label' => 'Building value on record', 'value' => Dec::round(Dec::norm($prop->building_value), 2), 'as_of' => null] : null,
            $prop->living_area_sqft ? ['label' => 'Living area', 'text' => number_format((int) $prop->living_area_sqft).' sq ft'.($dwellingLimit ? ' · $'.number_format((float) $dwellingLimit / (int) $prop->living_area_sqft).' per sq ft insured' : '')] : null,
        ]));

        return ['type' => 'property', 'id' => $prop->id, 'name' => $prop->name, 'link' => "real-estate/{$prop->id}", 'refs' => $refs, 'rows' => $rows,
            'inventory_link' => "real-estate/{$prop->id}?tab=systems", 'counts' => ['systems' => count($dwelling) + count($systems['other_structures'] ?? []) + count($appliances), 'belongings' => count($belongings)]];
    }

    private function item(object $a): array
    {
        $own = $this->linesFor('asset', $a->id)->merge($this->linesFor('vehicle', $a->id));
        $vehicle = in_array($a->kind, ['vehicle', 'boat', 'trailer', 'aircraft'], true);
        [$value, $basis, $asOf] = $this->assetValue($a, $vehicle);
        $limit = $this->limit($own, '/agreed|stated|hull|scheduled|physical damage|insured value|amount of insurance|jewel|value|item|coverage/', '/liabil|bodily|uninsured|underinsured|medical|towing|rental|roadside|passenger|personal effects|fuel spill/');
        $acv = ! $limit && $own->contains(fn ($l) => preg_match('/comprehensive|collision|other than collision|physical damage/i', $l->coverage));
        $row = $this->row('value', $vehicle ? 'Physical damage' : 'Insured value', $limit, $value, $value !== null ? "Today's value ({$basis})" : null, [], tight: 100,
            note: match (true) {
                $acv => 'Comprehensive and collision pay actual cash value at the time of loss'.($value !== null ? ', about $'.number_format((float) $value).' today' : '').'.',
                $limit !== null && $value !== null && Dec::cmp($limit, Dec::mul($value, '1.3')) > 0 => 'The limit is well above today\'s value. Agreed-value cover pays the limit; stated-value cover pays the lesser of the limit and actual cash value, so a high limit may cost premium it can\'t collect.',
                $limit === null => 'No value limit is recorded for this item on the policy.',
                default => null,
            });
        if ($acv) {
            $row['status'] = 'ok';
        }

        return ['type' => 'asset', 'id' => $a->id, 'name' => $a->name, 'link' => "assets/{$a->id}",
            'refs' => array_values(array_filter([$value !== null ? ['label' => ucfirst($basis), 'value' => Dec::round($value, 2), 'as_of' => $asOf] : null,
                $a->cost !== null ? ['label' => 'Cost', 'value' => Dec::round(Dec::norm($a->cost), 2), 'as_of' => $a->acquired_on] : null])),
            'rows' => [$row]];
    }

    /** Umbrella limit against net worth, with every underlying liability limit it sits on. */
    private function umbrella(object $p): array
    {
        $limit = $this->limit($this->lines, '/umbrella|excess|liabil|personal injury|each occurrence/', '/uninsured|underinsured/') ?? ($p->face_amount !== null ? Dec::norm($p->face_amount) : null);
        $nw = null;
        if ($this->ctx->canAny('ledger')) {
            try {
                $nw = app(NetWorthService::class)->compute($this->ctx)['net_worth'] ?? null;
            } catch (\Throwable) {
            }
        }
        $today = now()->toDateString();
        $others = $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('status', 'active')->where('id', '!=', $p->id)
            ->whereIn('kind', ['homeowners', 'auto', 'boat'])->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $today))->orderBy('kind')->orderBy('name')->get();
        $under = DB::table('policy_coverages')->whereIn('policy_id', $others->pluck('id'))->whereNull('archived_at')->where('line_kind', 'coverage')->get()->groupBy('policy_id');
        $items = [];
        foreach ($others as $o) {
            $m = $this->limit($under[$o->id] ?? collect(), '/liabil|bodily injury per (incident|accident|occurrence)|bodily injury/', '/uninsured|underinsured|passenger|per person|fungi|mold/');
            $items[] = ['name' => $o->name, 'value' => $m, 'basis' => $m === null ? 'no liability limit recorded' : 'underlying liability limit', 'link' => "insurance/{$o->id}", 'tag' => ucfirst($o->kind)];
        }

        return $this->row('umbrella', 'Umbrella over net worth', $limit, $nw !== null ? Dec::round($nw, 2) : null, $nw !== null ? 'Net worth' : null, $items, tight: 100,
            note: 'A common rule of thumb is an umbrella at least equal to net worth. Each underlying policy must carry the minimum liability limits the umbrella requires.');
    }

    /**
     * One limit-versus-recorded comparison. Status: short (recorded above the limit), tight (at or above `tight`% of it),
     * ok, info (nothing to compare against, or the recorded figure is only part of what the limit must cover), missing (no limit on file).
     */
    private function row(string $key, string $label, ?string $limit, ?string $recorded, ?string $recordedLabel, array $items, int $tight = 100, bool $share = true,
        ?string $note = null, array $links = [], bool $estimated = false): array
    {
        $recorded = $recorded !== null && ($items || Dec::cmp($recorded, '0') > 0) ? Dec::round($recorded, 2) : null;
        $pct = $limit !== null && $recorded !== null && Dec::cmp($limit, '0') > 0 ? (int) round((float) $recorded / (float) $limit * 100) : null;
        $status = match (true) {
            $limit === null => 'missing',
            $pct === null => 'info',
            $pct > 100 => 'short',
            ! $share => 'info',
            $pct >= $tight => 'tight',
            default => 'ok',
        };

        return ['key' => $key, 'label' => $label, 'limit' => $limit !== null ? Dec::round($limit, 2) : null, 'limit_estimated' => $estimated, 'recorded' => $recorded,
            'recorded_label' => $recordedLabel, 'share_pct' => $pct, 'status' => $status, 'note' => $note ?: null, 'items' => $items, 'links' => $links];
    }

    /** Lines insuring the subject plus whole-policy lines. */
    private function linesFor(string $type, string $id): Collection
    {
        return $this->lines->filter(fn ($l) => $l->subject_id === null || ($l->subject_type === $type && $l->subject_id === $id))->values();
    }

    private function limit(Collection $lines, string $re, ?string $not = null): ?string
    {
        return $lines->filter(fn ($l) => $l->limit_amount !== null && preg_match($re.'i', $l->coverage) && (! $not || ! preg_match($not.'i', $l->coverage)))
            ->map(fn ($l) => Dec::norm((string) $l->limit_amount))->sort(fn ($a, $b) => Dec::cmp($b, $a))->first();
    }

    private function umbrellaPolicy(): ?object
    {
        $today = now()->toDateString();

        return $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('status', 'active')->where('kind', 'umbrella')
            ->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $today))->orderByDesc('face_amount')->first(['id', 'name']);
    }

    /** Valuables: a replacement or insurance appraisal first. Vehicles: market value. Then cost. */
    private function assetValue(object $a, bool $vehicle): array
    {
        $nw = app(NetWorthService::class);
        $today = now()->toDateString();
        foreach ($vehicle ? ['market'] : ['replacement', 'insurance', 'market'] as $purpose) {
            [$v, , $asOf] = $nw->valuation('asset', $a->id, $today, $purpose);
            if ($v !== null) {
                return [$v, $purpose === 'market' ? 'market value' : "{$purpose} appraisal", $asOf];
            }
        }

        return $a->cost !== null ? [Dec::norm($a->cost), 'cost', $a->acquired_on] : [null, null, null];
    }

    private static function total(array $items): string
    {
        return Dec::add('0', ...array_values(array_filter(array_column($items, 'value'), fn ($v) => $v !== null)));
    }

    private static function items(array $systems, callable $link, ?string $tag = null): array
    {
        return array_map(fn ($i) => ['name' => $i['name'], 'value' => $i['value'], 'basis' => $i['basis'], 'link' => $link($i), 'tag' => $tag], $systems);
    }
}
