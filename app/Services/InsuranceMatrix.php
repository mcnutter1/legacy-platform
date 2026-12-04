<?php

namespace App\Services;

use App\Services\Valuation\InsuredValue;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The coverage matrix: what each home, vehicle, person and the household as a whole is insured for, read from the
 * recorded policies and coverage lines, with the gaps and recommendations that follow. Rules of thumb, not advice;
 * a missing line can mean "not recorded" as much as "not covered", and every finding says which.
 */
final class InsuranceMatrix
{
    private Collection $policies;

    private Collection $lines;

    private array $recs = [];

    private string $today;

    public function __construct(private readonly AccessContext $ctx) {}

    public function build(): array
    {
        $this->today = now()->toDateString();
        // In force today or starting later (a replacement bought ahead of the old one ending).
        $this->policies = $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $this->today))->get()->keyBy('id');
        $this->lines = DB::table('policy_coverages')->whereIn('policy_id', $this->policies->keys())->whereNull('archived_at')->get();

        $people = $this->ctx->canAny('household') ? $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->whereNull('death_date')
            ->orderBy('birth_date')->get(['id', 'display_name', 'birth_date']) : collect();
        $props = $this->ctx->canAny('real_estate') ? $this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->where('status', 'owned')
            ->whereNotIn('kind', ['land'])->orderBy('name')->get(['id', 'name', 'kind', 'scope_id', 'flood_zone', 'flood_risk']) : collect();
        $assets = $this->ctx->canAny('assets') ? $this->ctx->constrain(DB::table('assets'), 'assets', 'read')->whereNull('archived_at')->where('status', 'owned')
            ->whereIn('kind', ['vehicle', 'boat', 'trailer', 'aircraft', 'jewelry', 'art', 'collectible', 'wine', 'handbag'])->orderBy('name')->get(['id', 'name', 'kind']) : collect();

        $sections = array_values(array_filter([
            $this->homes($props),
            $this->vehicles($assets->whereIn('kind', ['vehicle', 'boat', 'trailer', 'aircraft'])),
            $this->liability($props, $assets),
            $this->family($people),
            $this->cyber(),
            $this->businesses(),
            $this->valuables($assets->whereIn('kind', ['jewelry', 'art', 'collectible', 'wine', 'handbag'])),
        ]));
        $this->exposures($props);
        // Recommendations a family member excluded; the cell they point at reads as not needed.
        $dismissed = $this->ctx->canAny('insurance') ? $this->ctx->constrain(DB::table('review_items'), 'insurance', 'read')->where('kind', self::DISMISS_KIND)
            ->where('status', 'dismissed')->whereNull('archived_at')->get(['dedup_key', 'resolution', 'resolved_at'])->keyBy(fn ($r) => substr((string) $r->dedup_key, strlen(self::DISMISS_PREFIX))) : collect();
        $excluded = [];
        foreach ($this->recs as $i => $r) {
            if (! isset($dismissed[$r['key']])) {
                continue;
            }
            $why = json_decode((string) $dismissed[$r['key']]->resolution, true)['note'] ?? null;
            $excluded[] = $r + ['note' => $why, 'dismissed_at' => $dismissed[$r['key']]->resolved_at];
            unset($this->recs[$i]);
            if (isset($r['cell'])) {
                foreach (is_array($r['cell'][0]) ? $r['cell'] : [$r['cell']] as [$sid, $rid, $col]) {
                    foreach ($sections as &$s) {
                        foreach ($s['rows'] as &$row) {
                            if ($s['id'] === $sid && $row['id'] === $rid && isset($row['cells'][$col]) && in_array($row['cells'][$col]['status'], ['gap', 'partial', 'review'], true)) {
                                $row['cells'][$col] = ['status' => 'optional', 'note' => $why ? mb_substr($why, 0, 40) : 'Excluded'];
                            }
                        }
                        unset($row);
                    }
                    unset($s);
                }
            }
        }
        $this->recs = array_values($this->recs);
        $summary = ['covered' => 0, 'partial' => 0, 'gap' => 0, 'review' => 0];
        foreach ($sections as $s) {
            foreach ($s['rows'] as $r) {
                foreach ($r['cells'] as $c) {
                    if (isset($summary[$c['status']])) {
                        $summary[$c['status']]++;
                    }
                }
            }
        }
        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($this->recs, fn ($a, $b) => [$rank[$a['priority']], $a['area']] <=> [$rank[$b['priority']], $b['area']]);

        return ['sections' => $sections, 'recommendations' => $this->recs, 'excluded' => $excluded, 'summary' => $summary,
            'note' => 'Read from the policies and coverage lines on file. A gap can mean the coverage is missing or just not recorded; check the declarations page before buying anything.'];
    }

    private function homes(Collection $props): ?array
    {
        if ($props->isEmpty()) {
            return null;
        }
        $home = ['homeowners'];
        $rows = [];
        $inventory = (new RealEstate\HomeSystemService($this->ctx))->classTotals($props->pluck('id')->all());
        $stored = (new RealEstate\HomeContents($this->ctx))->byProperty($props->pluck('id')->all());
        foreach ($props as $p) {
            $rental = in_array($p->kind, ['rental_str', 'rental_ltr', 'mixed'], true);
            $flood = $this->policiesCovering('property', $p->id, ['flood']);
            $c = [
                'dwelling' => $this->cell($this->find('property', $p->id, $home, '/dwelling|coverage a\b/')),
                'contents' => $this->cell($this->find('property', $p->id, $home, '/personal property|contents/', '/replacement cost/')),
                'replacement' => $this->cell($this->find('property', $p->id, $home, '/replacement cost/'), 'review'),
                'loss_of_use' => $this->cell($this->find('property', $p->id, $home, '/loss of use|additional living|fair rental/')),
                'liability' => $this->cell($this->find('property', $p->id, $home, '/liabil/', '/umbrella|excess|fungi|mold/')),
                'flood' => $this->cell($flood->isEmpty() ? collect() : $this->find('property', $p->id, ['flood'], '/dwelling|building/')->whenEmpty(fn () => $this->lines->whereIn('policy_id', $flood->keys())->take(1))),
                'water_backup' => $this->cell($this->find('property', $p->id, $home, '/water back|sewer|sump/')),
                'equipment' => $this->cell($this->find('property', $p->id, $home, '/equipment breakdown/'), 'optional'),
                'service_line' => $this->cell($this->find('property', $p->id, $home, '/service line|buried|utility line/'), 'optional'),
                'rental' => $rental ? $this->cell($this->find('property', $p->id, [...$home, 'business_owners', 'general_liability'], '/short.?term|home.?shar|rental|landlord|fair rental|business pursuit/')
                    ->merge($this->lines->whereIn('policy_id', $this->policies->whereIn('kind', ['business_owners', 'general_liability'])->keys())->take(1))) : ['status' => 'na'],
            ];
            $subject = ['type' => 'property', 'id' => $p->id, 'name' => $p->name];
            if ($c['dwelling']['status'] === 'gap') {
                $this->rec('high', 'Home & property', "No dwelling coverage recorded for {$p->name}", 'Add the homeowners (or landlord) policy and its declarations page, or insure the home.', $subject);
            }
            $risk = self::floodRisk($p->flood_risk, $p->flood_zone);
            $zone = $p->flood_zone ? 'Zone '.strtoupper((string) $p->flood_zone) : null;
            if ($c['flood']['status'] === 'gap' && $risk === 'minimal') {
                $c['flood'] = ['status' => 'optional', 'note' => $zone ?? 'Minimal risk'];
            } elseif ($c['flood']['status'] === 'gap' && $risk === 'high') {
                $this->rec('high', 'Home & property', "{$p->name} is in a high-risk flood zone with no flood policy", ($zone ? "{$zone} is " : 'This is ').'a FEMA special flood hazard area, and homeowners policies exclude flood. Mortgage lenders require flood insurance there; get NFIP and private quotes.', $subject, cell: ['home', $p->id, 'flood']);
            } elseif ($c['flood']['status'] === 'gap') {
                $this->rec('medium', 'Home & property', "No flood policy for {$p->name}", 'Homeowners policies exclude flood. Outside a high-risk zone a preferred-risk flood policy is usually inexpensive. '.($risk === 'moderate' ? ($zone ? "{$zone} is " : 'It is ').'a moderate-risk area.' : 'Set the flood zone on the property (FEMA flood map) to sharpen this, or exclude it.'), $subject, cell: ['home', $p->id, 'flood']);
            }
            if ($c['water_backup']['status'] === 'gap') {
                $this->rec('medium', 'Home & property', "No water backup coverage on {$p->name}", 'Sewer, drain and sump-pump backup is excluded unless endorsed. Add the endorsement (commonly $10K–$50K).', $subject, cell: ['home', $p->id, 'water_backup']);
            }
            if ($c['replacement']['status'] === 'review') {
                $this->rec('low', 'Home & property', "Confirm replacement cost on {$p->name}", 'No replacement-cost line is recorded. Actual cash value settles contents and roofs after depreciation; check the declarations page.', $subject, cell: ['home', $p->id, 'replacement']);
            }
            $appliances = $inventory[$p->id]['personal_property'] ?? null;
            $kept = $stored[$p->id]['total'] ?? null;
            $belongings = $appliances !== null || $kept !== null ? Dec::add($appliances ?? '0', $kept ?? '0') : null;
            $contents = $c['contents']['limit'] ?? null;
            $what = match (true) {
                $appliances !== null && $kept !== null => 'The freestanding appliances in the home inventory and the belongings recorded as stored there',
                $kept !== null => 'The belongings recorded in Assets as stored there',
                default => 'The freestanding appliances and equipment in the home inventory',
            };
            $rest = $kept !== null ? 'before anything not yet recorded' : 'before furniture, clothing and electronics';
            if ($belongings && $contents && Dec::cmp($belongings, $contents) > 0) {
                $this->rec('high', 'Home & property', "Contents limit on {$p->name} is below what is recorded", "{$what} would cost about $"
                    .number_format((float) $belongings).' to replace, more than the $'.number_format((float) $contents)." personal property limit, {$rest}. Raise the limit or schedule high-value items.",
                    $subject, cell: ['home', $p->id, 'contents']);
            } elseif ($belongings && $contents && Dec::cmp(Dec::mul($belongings, '2'), $contents) > 0) {
                $this->rec('medium', 'Home & property', "Check the contents limit on {$p->name}", "{$what} already use ".round((float) $belongings / (float) $contents * 100)
                    ."% of the personal property limit, {$rest}. A room-by-room estimate usually lands well above this.", $subject, cell: ['home', $p->id, 'contents']);
            }
            $structures = $inventory[$p->id]['other_structures'] ?? null;
            $structuresLimit = $this->max($this->find('property', $p->id, $home, '/other structures|coverage b\b/'));
            if ($structures && $structuresLimit && Dec::cmp($structures, $structuresLimit) > 0) {
                $this->rec('high', 'Home & property', "Other structures limit on {$p->name} is below what is recorded", 'Detached structures and yard equipment in the home inventory (fence, patio, pool, hot tub, pergola…) would cost about $'
                    .number_format((float) $structures).' to replace, more than the $'.number_format((float) $structuresLimit).' other structures limit. Raise Coverage B (often set at 10% of the dwelling by default).', $subject);
            } elseif ($structures && $structuresLimit && Dec::cmp(Dec::mul($structures, '4'), Dec::mul($structuresLimit, '3')) > 0) {
                $this->rec('medium', 'Home & property', "Check the other structures limit on {$p->name}", 'Recorded detached structures and yard equipment already use '.round((float) $structures / (float) $structuresLimit * 100)
                    .'% of the other structures limit; hardscape and outbuildings not in the inventory count too.', $subject);
            }
            $mechanical = Dec::add($inventory[$p->id]['dwelling'] ?? '0', $appliances ?? '0');
            if ($c['equipment']['status'] === 'optional' && Dec::cmp($mechanical, '50000') >= 0) {
                $this->rec('low', 'Home & property', "Consider equipment breakdown coverage on {$p->name}", 'The home inventory lists about $'.number_format((float) $mechanical)
                    .' of systems and appliances. Equipment breakdown (often $50–$100 a year) pays for electrical or mechanical failure — a furnace, generator or appliance control board — which the base policy and most warranties exclude after the first year.',
                    $subject, cell: ['home', $p->id, 'equipment']);
            }
            if ($rental && $c['rental']['status'] === 'gap') {
                $this->rec('high', 'Home & property', ($p->kind === 'rental_str' ? 'Short-term rental' : 'Rental').' coverage not confirmed for '.$p->name,
                    'Homeowners policies often exclude or limit paying guests and rental income. Confirm a home-sharing / short-term rental endorsement or a landlord policy covering guest liability and lost rent, and that the umbrella lists the rental.', $subject, cell: ['home', $p->id, 'rental']);
            }
            $rows[] = ['id' => $p->id, 'label' => $p->name, 'sublabel' => self::PROPERTY_LABEL[$p->kind] ?? ucfirst($p->kind), 'link' => "real-estate/{$p->id}", 'cells' => $c];
        }

        return ['id' => 'home', 'label' => 'Home & property', 'description' => 'Each home: the building, belongings, liability and the perils standard policies leave out.',
            'columns' => self::cols(['dwelling' => 'Dwelling', 'contents' => 'Contents', 'replacement' => 'Replacement cost', 'loss_of_use' => 'Loss of use', 'liability' => 'Liability',
                'flood' => 'Flood', 'water_backup' => 'Water backup', 'equipment' => 'Equipment breakdown', 'service_line' => 'Service line', 'rental' => 'Rental / guests']), 'rows' => $rows];
    }

    private function vehicles(Collection $vehicles): ?array
    {
        if ($vehicles->isEmpty()) {
            return null;
        }
        $kinds = ['auto', 'boat'];
        $rows = [];
        $lowUm = [];
        foreach ($vehicles as $v) {
            $towed = $v->kind === 'trailer';
            $liab = $this->find('asset', $v->id, $kinds, '/liabil|bodily injury/', '/uninsured|underinsured|passenger/');
            $um = $this->find('asset', $v->id, $kinds, '/uninsured|underinsured/', '/property damage/');
            $c = [
                'liability' => $towed ? ['status' => 'na', 'note' => 'Follows the towing vehicle'] : $this->cell($liab),
                'um' => $towed ? ['status' => 'na'] : $this->cell($um),
                'medical' => $towed ? ['status' => 'na'] : $this->cell($this->find('asset', $v->id, $kinds, '/personal injury protection|\bpip\b|medical/')),
                'physical' => $this->cell($this->find('asset', $v->id, $kinds, $v->kind === 'vehicle' ? '/collision|comprehensive/' : '/property damage|hull|physical damage|trailer|collision|comprehensive/', '/liabil|uninsured/')),
                'roadside' => $this->cell($this->find('asset', $v->id, $kinds, '/roadside|towing|rental car|rental reimbursement/'), 'optional'),
            ];
            $lim = $this->max($liab);
            $umLim = $this->max($um);
            if (! $towed && $c['liability']['status'] === 'gap') {
                $this->rec('high', 'Vehicles & watercraft', "No liability coverage recorded for {$v->name}", 'Add the policy that insures it, or its liability limits if they are missing.', ['type' => 'asset', 'id' => $v->id, 'name' => $v->name]);
            }
            if ($lim && $umLim && Dec::cmp($umLim, $lim) < 0) {
                $c['um']['status'] = 'partial';
                $c['um']['note'] = 'Below the liability limit';
                foreach ($um->pluck('policy_id')->unique() as $pid) {
                    $lowUm[$pid][] = $v->name;
                }
            }
            $rows[] = ['id' => $v->id, 'label' => $v->name, 'sublabel' => ucfirst($v->kind), 'link' => "assets/{$v->id}", 'cells' => $c];
        }
        foreach ($lowUm as $pid => $names) {
            $this->rec('medium', 'Vehicles & watercraft', 'Uninsured motorist below liability on '.$this->policies[$pid]->name,
                'Uninsured/underinsured motorist coverage pays your own family when the at-fault driver has too little insurance. It is set lower than your liability limit on '.implode(', ', $names).'; matching it is usually inexpensive.', null, $pid);
        }

        return ['id' => 'vehicles', 'label' => 'Vehicles & watercraft', 'description' => 'Each car, boat and trailer: liability, uninsured motorist, medical and damage to the vehicle.',
            'columns' => self::cols(['liability' => 'Liability', 'um' => 'Uninsured motorist', 'medical' => 'Medical / PIP', 'physical' => 'Physical damage', 'roadside' => 'Roadside & rental']), 'rows' => $rows];
    }

    private function liability(Collection $props, Collection $assets): array
    {
        $homeLiab = $this->find(null, null, ['homeowners'], '/liabil/', '/umbrella|excess|fungi|mold/');
        $autos = $assets->where('kind', 'vehicle');
        $weakest = null;
        foreach ($autos as $v) {
            $ls = $this->find('asset', $v->id, ['auto'], '/liabil|bodily injury/', '/uninsured|underinsured|passenger/');
            $m = $this->max($ls);
            if ($m !== null && ($weakest === null || Dec::cmp($m, $weakest[0]) < 0)) {
                $weakest = [$m, $ls];
            }
        }
        $umbrella = $this->find(null, null, null, '/umbrella|excess liab|personal excess/', '/uninsured/')
            ->merge($this->lines->whereIn('policy_id', $this->policies->where('kind', 'umbrella')->keys())->filter(fn ($l) => $l->line_kind === 'coverage'));
        $umbrellaLimit = $this->max($umbrella) ?? $this->policies->where('kind', 'umbrella')->max(fn ($p) => $p->face_amount !== null ? (float) $p->face_amount : null);
        $excessUm = $this->find(null, null, null, '/excess (uninsured|underinsured|um)|umbrella.*(uninsured|underinsured)|(uninsured|underinsured).*(umbrella|excess)/');
        $boats = $assets->where('kind', 'boat');
        $rentals = $props->whereIn('kind', ['rental_str', 'rental_ltr', 'mixed']);
        $boards = $this->ctx->canAny('compensation') ? $this->ctx->constrain(DB::table('employments'), 'compensation', 'read')->whereNull('archived_at')->where('kind', 'board')
            ->where(fn ($q) => $q->whereNull('end_on')->orWhere('end_on', '>=', $this->today))->pluck('employer_name')->filter()->unique()->values() : collect();
        $do = $this->lines->filter(fn ($l) => preg_match('/d&o|directors|officers/i', $l->coverage))->values();
        $c = [
            'home' => $props->isEmpty() ? ['status' => 'na'] : $this->cell($homeLiab),
            'auto' => $autos->isEmpty() ? ['status' => 'na'] : ($weakest ? $this->cell($weakest[1]) + ($autos->count() > 1 ? ['note' => 'Lowest across vehicles'] : []) : $this->cell(collect())),
            'watercraft' => $boats->isEmpty() ? ['status' => 'na'] : $this->cell($this->find(null, null, ['boat'], '/liabil/', '/uninsured/')),
            'umbrella' => $umbrella->isEmpty() && $umbrellaLimit === null ? ['status' => 'gap'] : $this->cell($umbrella),
            'excess_um' => $excessUm->isEmpty() ? ['status' => 'review', 'note' => 'Not recorded'] : $this->cell($excessUm),
            'employees' => $this->cell($this->find(null, null, null, '/workers.?comp|household employee|domestic employee/'), 'optional'),
            'board' => $boards->isEmpty() ? ['status' => 'na'] : ($do->isEmpty() ? ['status' => 'review', 'note' => self::names($boards->all())] : $this->cell($do)),
        ];
        if ($boards->isNotEmpty() && $do->isEmpty()) {
            $this->rec('medium', 'Liability', 'Confirm D&O protection for '.self::names($boards->all()).' board '.($boards->count() > 1 ? 'seats' : 'seat'),
                'Personal umbrellas exclude board service. Get a copy of the company\'s D&O policy (ideally with Side A cover) and its indemnification agreement; for nonprofit boards, add a nonprofit D&O endorsement to the umbrella.',
                cell: ['liability', 'household', 'board']);
        }
        if ($c['umbrella']['status'] === 'gap') {
            $this->rec('high', 'Liability', 'No umbrella (personal excess liability) policy', 'An umbrella sits over home, auto and boat liability for lawsuits beyond those limits. $1M–$5M is typically a few hundred dollars a year; carriers set minimum underlying limits.');
        } else {
            $nw = $this->netWorth();
            if ($nw !== null && $umbrellaLimit !== null && Dec::cmp((string) $umbrellaLimit, $nw) < 0) {
                $this->rec('medium', 'Liability', 'Umbrella limit is below net worth', 'The umbrella is $'.number_format((float) $umbrellaLimit).' against a net worth of about $'.number_format((float) $nw, 0).'. A common rule of thumb is an umbrella at least equal to net worth.');
            }
            $this->rec('low', 'Liability', 'Confirm the umbrella schedules every exposure', 'Check that the umbrella lists each vehicle'.($boats->count() ? ', the boat' : '').($rentals->count() ? ', the rental property' : '').' and any golf cart or recreational vehicle, and that underlying limits meet its requirements.');
        }
        if ($c['excess_um']['status'] === 'review' && $autos->count()) {
            $this->rec('medium', 'Liability', 'Ask about excess uninsured motorist on the umbrella', 'Most umbrellas only pay when you are liable. Excess UM/UIM extends the umbrella to your family\'s injuries caused by an under-insured driver; many carriers offer it as an option.', cell: ['liability', 'household', 'excess_um']);
        }

        return ['id' => 'liability', 'label' => 'Liability & umbrella', 'description' => 'The household\'s protection against lawsuits: each underlying limit and the umbrella above them.',
            'columns' => self::cols(['home' => 'Home liability', 'auto' => 'Auto liability', 'watercraft' => 'Watercraft liability', 'umbrella' => 'Umbrella', 'excess_um' => 'Excess UM / UIM', 'employees' => 'Household employees', 'board' => 'Board service (D&O)']),
            'rows' => [['id' => 'household', 'label' => 'Household', 'sublabel' => null, 'link' => null, 'cells' => $c]]];
    }

    private function family(Collection $people): ?array
    {
        if ($people->isEmpty()) {
            return null;
        }
        $salary = $this->ctx->canAny('compensation') ? $this->ctx->constrain(DB::table('employments'), 'compensation', 'read')->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('end_on')->orWhere('end_on', '>=', $this->today))->get(['person_id', 'base_salary'])->groupBy('person_id') : collect();
        $rows = [];
        $noHealth = $noIdentity = [];
        foreach ($people as $person) {
            $age = $person->birth_date ? (int) floor((strtotime($this->today) - strtotime((string) $person->birth_date)) / 31557600) : null;
            $adult = $age === null || $age >= 18;
            $mine = $this->policiesFor($person->id);
            $life = $mine->whereIn('kind', InsuranceService::LIFE_KINDS);
            $face = $life->reduce(fn ($s, $p) => Dec::add($s, $this->personFace($p, $person->id)), '0');
            $group = $life->filter(fn ($p) => $p->kind === 'group_life' || $p->employer_sponsored || $p->employment_id)->reduce(fn ($s, $p) => Dec::add($s, $this->personFace($p, $person->id)), '0');
            $health = $mine->where('kind', 'health');
            $dental = $health->filter(fn ($p) => preg_match('/dental/i', $p->name));
            $vision = $health->filter(fn ($p) => preg_match('/vision/i', $p->name));
            $medical = $health->reject(fn ($p) => preg_match('/dental|vision/i', $p->name));
            $working = $salary->has($person->id);
            $pay = $working ? $salary[$person->id]->reduce(fn ($s, $e) => Dec::add($s, Dec::norm((string) ($e->base_salary ?? '0'))), '0') : '0';
            $disability = $mine->where('kind', 'disability');
            $ltc = $mine->where('kind', 'long_term_care');
            $ltcRider = $this->lines->whereIn('policy_id', $life->keys())->filter(fn ($l) => preg_match('/chronic illness|long.?term care/i', $l->coverage) && in_array($l->subject_id, [null, $person->id], true));
            $identity = $this->lines->whereIn('policy_id', $mine->where('kind', 'cyber')->keys())->filter(fn ($l) => preg_match('/identity/i', $l->coverage) && $l->line_kind === 'coverage');
            $subject = ['type' => 'person', 'id' => $person->id, 'name' => $person->display_name];

            $lifeCell = $life->isEmpty() ? ['status' => $adult ? 'gap' : 'optional'] : ['status' => 'covered', 'limit' => $face, 'policies' => $this->refs($life)]
                + (Dec::cmp($group, '0') > 0 ? ['note' => '$'.number_format((float) $group).' ends with employment'] : []);
            if ($adult && $life->isEmpty()) {
                $this->rec($working ? 'high' : 'medium', 'Family', "No life insurance recorded for {$person->display_name}", $working ? 'A working parent\'s income usually needs replacing for the family; term life is the inexpensive way to do it.' : 'A non-earning spouse\'s childcare and household work would cost money to replace; consider a term policy.', $subject);
            } elseif ($adult && $working && Dec::cmp($pay, '0') > 0 && Dec::cmp($face, Dec::mul($pay, '10')) < 0) {
                $lifeCell['status'] = 'partial';
                $lifeCell['note'] = 'Under 10× salary';
                $this->rec('medium', 'Family', "Life insurance for {$person->display_name} is under 10× salary", 'Total death benefit is $'.number_format((float) $face).' against $'.number_format((float) $pay).' of base pay. Rules of thumb run 10–15× income, adjusted for debts, education goals and assets.', $subject);
            }
            if ($adult && Dec::cmp($group, '0') > 0 && Dec::cmp($group, $face) === 0) {
                $this->rec('medium', 'Family', "All of {$person->display_name}'s life insurance is through an employer", 'Group life ends with the job. Consider individual term coverage you own.', $subject);
            }
            $disabilityCell = $disability->isNotEmpty() ? $this->policyCell($disability) : ['status' => $adult && $working ? 'gap' : ($adult ? 'optional' : 'na')];
            if ($disabilityCell['status'] === 'gap') {
                $this->rec('high', 'Family', "No disability insurance recorded for {$person->display_name}", 'Long-term disability protects the income everything else depends on. Record any employer group LTD (it is commonly capped at a percentage of pay and taxable if the employer pays the premium) and consider an individual own-occupation policy to fill the gap.', $subject, cell: ['family', $person->id, 'disability']);
            }
            $ltcCell = $ltc->isNotEmpty() ? $this->policyCell($ltc)
                : ($ltcRider->isNotEmpty() ? ['status' => 'partial', 'limit' => $this->max($ltcRider), 'text' => 'Chronic illness rider (reduces death benefit)', 'policies' => $this->refs($this->policies->only($ltcRider->pluck('policy_id')->unique()->all()))]
                    : ['status' => $adult && ($age ?? 0) >= 40 ? 'gap' : ($adult ? 'optional' : 'na')]);
            if ($ltcCell['status'] === 'gap') {
                $this->rec('low', 'Family', "Plan for long-term care for {$person->display_name}", 'Long-term care is cheapest to insure in your 40s and 50s. Options include a traditional LTC policy, a hybrid life/LTC policy or a chronic-illness rider.', $subject, cell: ['family', $person->id, 'ltc']);
            }
            if ($medical->isEmpty()) {
                $noHealth[] = $person->display_name;
            }
            if (! $adult && $age !== null && $age >= 14 && $age < 16) {
                $this->rec('low', 'Family', "{$person->display_name} will be driving soon", 'Adding a teen driver raises auto premiums and liability exposure; plan the auto and umbrella changes before they get a permit.', $subject);
            }
            $rows[] = ['id' => $person->id, 'label' => $person->display_name, 'sublabel' => $age !== null ? ($adult ? "Age {$age}" : "Child, {$age}") : null, 'link' => "family/people/{$person->id}", 'cells' => [
                'life' => $lifeCell,
                'health' => $medical->isNotEmpty() ? $this->policyCell($medical) : ['status' => 'gap'],
                'dental' => $dental->isNotEmpty() ? $this->policyCell($dental) : ['status' => 'optional'],
                'vision' => $vision->isNotEmpty() ? $this->policyCell($vision) : ['status' => 'optional'],
                'disability' => $disabilityCell,
                'ltc' => $ltcCell,
                'identity' => $identity->isNotEmpty() ? $this->cell($identity) : ['status' => 'gap'],
            ]];
            if ($identity->isEmpty()) {
                $noIdentity[] = $person->display_name;
            }
        }
        if ($noHealth) {
            $this->rec('high', 'Family', 'No health insurance recorded for '.self::names($noHealth), 'Add the medical plan that covers them.');
        }
        if ($noIdentity) {
            $this->rec('low', 'Cyber & identity', 'No identity theft coverage for '.self::names($noIdentity), 'Identity recovery covers the costs and legal help to restore a stolen identity; it is often part of a family cyber policy.');
        }

        return ['id' => 'family', 'label' => 'Family: life, health & income', 'description' => 'Each person: death benefit, health plans, income protection and identity recovery.',
            'columns' => self::cols(['life' => 'Life', 'health' => 'Medical', 'dental' => 'Dental', 'vision' => 'Vision', 'disability' => 'Disability', 'ltc' => 'Long-term care', 'identity' => 'Identity theft']), 'rows' => $rows];
    }

    private function cyber(): array
    {
        $k = ['cyber'];
        $c = [
            'attack' => $this->cell($this->find(null, null, $k, '/cyber attack|malware|data recovery|system restoration/')),
            'extortion' => $this->cell($this->find(null, null, $k, '/extortion|ransom/')),
            'fraud' => $this->cell($this->find(null, null, $k, '/online fraud|fraud(?!.*title)|scam/', '/crypto|title/')),
            'breach' => $this->cell($this->find(null, null, $k, '/data breach/')),
            'bullying' => $this->cell($this->find(null, null, $k, '/bully|harass/'), 'optional'),
            'identity' => $this->cell($this->find(null, null, $k, '/identity (recovery|theft)/', '/case management|legal|wages|counsel/')),
            'title' => $this->cell($this->find(null, null, $k, '/title fraud/'), 'optional'),
            'business' => $this->cell($this->find(null, null, $k, '/home business|business/'), 'optional'),
        ];
        // A single cyber line without detail covers the policy's whole scope.
        $generic = $this->find(null, null, $k, '/^cyber$/');
        foreach (['attack', 'extortion', 'fraud', 'breach'] as $col) {
            if ($c[$col]['status'] === 'gap' && $generic->isNotEmpty()) {
                $c[$col] = $this->cell($generic, 'review') + ['note' => 'Recorded as one cyber limit'];
            }
        }
        if ($this->policies->where('kind', 'cyber')->isEmpty()) {
            $this->rec('medium', 'Cyber & identity', 'No personal cyber policy', 'Personal cyber policies cover online fraud and scams, ransomware, data recovery and identity theft, which homeowners policies mostly exclude.');
        }
        foreach ($this->policies->where('kind', 'cyber')->where('term_start', '>', $this->today) as $p) {
            $this->rec('low', 'Cyber & identity', "{$p->name} starts ".date('M j, Y', strtotime((string) $p->term_start)), 'Report anything discovered before then to the previous carrier; claims must reach the insurer within 60 days of discovery.', null, $p->id);
        }

        return ['id' => 'cyber', 'label' => 'Cyber & identity', 'description' => 'The household\'s online risks: hacking, ransom, fraud and scams, data breaches, bullying and identity theft.',
            'columns' => self::cols(['attack' => 'Cyber attack', 'extortion' => 'Extortion', 'fraud' => 'Online fraud', 'breach' => 'Data breach', 'bullying' => 'Cyberbullying',
                'identity' => 'Identity recovery', 'title' => 'Home title fraud', 'business' => 'Home business']),
            'rows' => [['id' => 'household', 'label' => 'Household', 'sublabel' => null, 'link' => null, 'cells' => $c]]];
    }

    private function valuables(Collection $items): ?array
    {
        if ($items->isEmpty()) {
            return null;
        }
        $rows = [];
        foreach ($items as $a) {
            $lines = $this->lines->where('subject_type', 'asset')->where('subject_id', $a->id);
            // Insurance value is its own track: the replacement/insured valuation, never market value.
            $iv = InsuredValue::for($this->ctx->workspace->id, 'asset', $a->id);
            $appraised = $iv['appraised_on'] ?? null;
            $fresh = $appraised && $appraised >= now()->subYears(3)->toDateString();
            $subject = ['type' => 'asset', 'id' => $a->id, 'name' => $a->name];
            $c = [
                'insured_value' => $iv ? ['status' => 'optional', 'limit' => $iv['value'], 'note' => ($iv['appraisal'] ? 'Appraisal ' : 'Estimate ').date('M Y', strtotime($iv['as_of']))] : ['status' => 'gap', 'note' => 'No replacement value'],
                'scheduled' => $this->cell($lines),
                'appraisal' => $fresh ? ['status' => 'covered', 'text' => 'Appraised '.date('M Y', strtotime((string) $appraised))]
                    : ($appraised ? ['status' => 'partial', 'text' => 'Appraised '.date('M Y', strtotime((string) $appraised))]
                    : ($iv ? ['status' => 'partial', 'note' => 'Estimate only'] : ['status' => 'gap'])),
            ];
            $limit = $c['scheduled']['limit'] ?? null;
            if ($lines->isEmpty()) {
                $this->rec('medium', 'Valuables', "{$a->name} is not scheduled", 'Homeowners policies cap theft of jewelry, art and collectibles at a few thousand dollars. Scheduling it on a valuable-articles floater covers loss and mysterious disappearance at an agreed value, usually with no deductible.'
                    .($iv ? ' Its replacement value on file is $'.number_format((float) $iv['value']).'.' : ''), $subject, cell: ['valuables', $a->id, 'scheduled']);
            } elseif ($iv && $limit !== null && Dec::cmp($limit, $iv['value']) < 0) {
                $c['scheduled'] = ['status' => 'partial', 'note' => 'Under by $'.number_format((float) Dec::sub($iv['value'], $limit))] + $c['scheduled'];
                $this->rec('medium', 'Valuables', "{$a->name} is scheduled below its replacement value", 'Scheduled for $'.number_format((float) $limit).' but replacement is estimated at $'.number_format((float) $iv['value'])
                    .'. Agreed-value schedules pay the scheduled amount, so ask the carrier to raise it (with an appraisal).', $subject, cell: ['valuables', $a->id, 'scheduled']);
            }
            if (! $fresh) {
                $this->rec('low', 'Valuables', "Get a current appraisal for {$a->name}", $iv && ! $appraised
                    ? 'The replacement value on file is an estimate, not an appraisal. Insurers schedule valuables at a certified appraisal; get one before scheduling, then every 3–5 years.'
                    : 'Insurers schedule valuables at appraised value; refresh it every 3–5 years so the limit keeps up with replacement cost.', $subject, cell: ['valuables', $a->id, 'appraisal']);
            }
            $rows[] = ['id' => $a->id, 'label' => $a->name, 'sublabel' => ucfirst($a->kind), 'link' => "assets/{$a->id}", 'cells' => $c];
        }

        return ['id' => 'valuables', 'label' => 'Valuables', 'description' => 'Jewelry, art and collections: scheduled for agreed value, with a current appraisal.',
            'columns' => self::cols(['insured_value' => 'Replacement value', 'scheduled' => 'Scheduled limit', 'appraisal' => 'Appraisal (3 yrs)']), 'rows' => $rows];
    }

    private const PROPERTY_LABEL = ['primary' => 'Primary home', 'second_home' => 'Second home', 'rental_ltr' => 'Long-term rental', 'rental_str' => 'Short-term rental', 'mixed' => 'Mixed use', 'commercial' => 'Commercial'];

    public const BUSINESS_KINDS = ['llc', 'corporation', 's_corp', 'c_corp', 'partnership', 'sole_prop'];

    /** Each operating entity: cyber (a business policy or a home-business endorsement naming it), liability and property cover. */
    private function businesses(): ?array
    {
        if (! $this->ctx->canAny('governance')) {
            return null;
        }
        $entities = $this->ctx->constrain(DB::table('legal_entities'), 'governance', 'read')->whereNull('archived_at')->whereNull('dissolved_on')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->whereIn('kind', self::BUSINESS_KINDS)->orderBy('name')->get(['id', 'name', 'kind']);
        if ($entities->isEmpty()) {
            return null;
        }
        $norm = fn ($s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $s));
        $rows = [];
        foreach ($entities as $e) {
            // Lines linked to the entity, lines that name it, and every coverage line of policies the entity owns.
            $ownedIds = $this->policies->filter(fn ($p) => $p->owner_type === 'entity' && $p->owner_id === $e->id)->keys();
            $mine = $this->lines->filter(fn ($l) => $l->line_kind === 'coverage' && (($l->subject_type === 'entity' && $l->subject_id === $e->id)
                || str_contains($norm($l->coverage.' '.$l->limit_text), $norm($e->name)) || $ownedIds->contains($l->policy_id)));
            $of = fn (array $kinds, string $re) => $mine->filter(fn ($l) => in_array($this->policies[$l->policy_id]->kind, $kinds, true) && preg_match($re.'i', $l->coverage));
            $cyber = $mine->filter(fn ($l) => $this->policies[$l->policy_id]->kind === 'cyber' || preg_match('/cyber/i', $l->coverage));
            $homeBusiness = $cyber->contains(fn ($l) => preg_match('/home business/i', $l->coverage));
            $ownCyber = $cyber->contains(fn ($l) => ! preg_match('/home business/i', $l->coverage));
            $professional = $this->cell($of(['professional_liability'], '/./'));
            $c = [
                'cyber' => $this->cell($cyber->sortByDesc(fn ($l) => (float) ($l->limit_amount ?? 0))) + ($homeBusiness && ! $ownCyber ? ['note' => 'Home-business endorsement'] : []),
                // A consulting business with E&O rarely needs general liability unless clients visit or contracts demand it.
                'general' => $this->cell($of(['general_liability', 'business_owners'], '/./'), $professional['status'] === 'covered' ? 'optional' : 'gap'),
                'professional' => $professional,
                'property' => $this->cell($of(['business_owners'], '/property|contents|equipment/'), 'optional'),
                'workers' => $this->cell($of(['workers_comp', 'business_owners'], '/workers|employer/'), 'optional'),
            ];
            $subject = ['type' => 'entity', 'id' => $e->id, 'name' => $e->name];
            if ($c['general']['status'] === 'gap' && $c['professional']['status'] === 'gap') {
                $this->rec('medium', 'Business & entities', "No business liability for {$e->name}",
                    'Homeowners and umbrella policies exclude business pursuits, and the LLC only shields personal assets from the business\'s debts, not from your own professional errors. If it consults, advises or has clients, professional liability (E&O) is the core cover; add general liability if clients or vendors visit or you sign contracts that require it.',
                    $subject, cell: [['business', $e->id, 'general'], ['business', $e->id, 'professional']]);
            }
            if ($c['cyber']['status'] === 'gap') {
                $this->rec('low', 'Business & entities', "No cyber cover for {$e->name}", 'A home-business endorsement on a personal cyber policy, or a small-business cyber policy, covers the business\'s data breaches, ransomware and funds-transfer fraud.', $subject, cell: ['business', $e->id, 'cyber']);
            } elseif ($homeBusiness && ! $ownCyber) {
                $this->rec('low', 'Business & entities', "Confirm {$e->name} still qualifies for home-business cyber cover",
                    'The endorsement only applies while the business is run from the insured home by resident relatives with no other employees, earns under $100,000 a year, and is not home sharing/rental, crypto mining, debt collection or social media influencing. Its claims share the household\'s cyber limit.', $subject);
            }
            $rows[] = ['id' => $e->id, 'label' => $e->name, 'sublabel' => $e->kind === 'llc' ? 'LLC' : ucwords(str_replace('_', ' ', $e->kind)), 'link' => "businesses/{$e->id}", 'cells' => $c];
        }
        // Claims-made E&O only answers claims for work after its retroactive date, and only while in force (or during a tail).
        foreach ($this->policies->where('kind', 'professional_liability')->whereNull('retroactive_date') as $p) {
            $this->rec('low', 'Business & entities', "Record the retroactive date on {$p->name}", 'Claims-made E&O covers only work done after the retroactive date. Keep it continuous when renewing or switching carriers, and buy a tail (extended reporting period) if the business closes.', null, $p->id);
        }

        return ['id' => 'business', 'label' => 'Business & entities', 'description' => 'Each operating business: cyber, liability to clients and the public, its own property and employees.',
            'columns' => self::cols(['cyber' => 'Cyber', 'general' => 'General liability', 'professional' => 'Professional (E&O)', 'property' => 'Business property', 'workers' => 'Workers comp']), 'rows' => $rows];
    }

    /** Exposures that come with wealth and roles rather than with a specific item: boards, entities, trusts, staff, high-value homes. */
    private function exposures(Collection $props): void
    {
        $has = fn (string $re) => $this->lines->contains(fn ($l) => preg_match($re.'i', $l->coverage));
        if ($this->ctx->canAny('governance')) {
            $entities = $this->ctx->constrain(DB::table('legal_entities'), 'governance', 'read')->whereNull('archived_at')->whereNull('dissolved_on')
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->get(['id', 'name', 'kind']);
            if ($entities->where('kind', 'trust')->isNotEmpty() && $props->isNotEmpty()) {
                $this->rec('low', 'Home & property', 'Name your trusts on the property and umbrella policies',
                    'If a home is (or will be) deeded to '.self::names($entities->where('kind', 'trust')->pluck('name')->all()).', the trust and its trustees must be named insureds on the homeowners and umbrella policies or a claim can be denied.');
            }
        }
        if ($has('/workers.?comp|household employee|domestic employee/') && ! $has('/employment practices|epli/')) {
            $this->rec('low', 'Liability', 'Add employment practices liability for household staff',
                'Workers compensation covers staff injuries, not claims of wrongful termination, discrimination or harassment. Many private-client umbrellas offer personal EPLI as an add-on.');
        }
        $private = '/chubb|pure|privilege|aig|private client|cincinnati|vault|berkley one|nationwide private|ace /';
        foreach ($props as $p) {
            $dwelling = $this->max($this->find('property', $p->id, ['homeowners'], '/dwelling/'));
            $carriers = $this->policiesCovering('property', $p->id, ['homeowners'])->pluck('carrier')->filter();
            if ($dwelling && Dec::cmp($dwelling, '1000000') >= 0 && $carriers->isNotEmpty() && ! $carriers->contains(fn ($c) => preg_match($private.'i', (string) $c))) {
                $this->rec('low', 'Home & property', "Quote a high-value home carrier for {$p->name}",
                    'Private-client carriers (e.g. Chubb, PURE, AIG Private Client, Cincinnati, Vault) typically add guaranteed or extended replacement cost, a cash-out option without rebuilding, no depreciation on contents, broader water cover and risk-consulting visits. Worth a comparison quote at this dwelling limit.', ['type' => 'property', 'id' => $p->id, 'name' => $p->name]);
            }
        }
    }

    private static function cols(array $m): array
    {
        return array_map(fn ($k, $v) => ['id' => $k, 'label' => $v], array_keys($m), $m);
    }

    private static function names(array $n): string
    {
        return count($n) > 1 ? implode(', ', array_slice($n, 0, -1)).' and '.end($n) : $n[0];
    }

    /**
     * Coverage lines matching $re on policies of $kinds (null = any). For an item: its own lines plus the whole-policy lines of
     * policies that insure it; for the household (no item): every matching line.
     */
    private function find(?string $type, ?string $id, ?array $kinds, string $re, ?string $not = null): Collection
    {
        $pids = $this->policies->when($kinds !== null, fn ($c) => $c->whereIn('kind', $kinds))->keys();
        $covering = $id ? $this->lines->whereIn('policy_id', $pids)->where('subject_type', $type)->where('subject_id', $id)->pluck('policy_id')->unique() : $pids;

        return $this->lines->whereIn('policy_id', $covering)->filter(fn ($l) => in_array($l->line_kind, ['coverage', 'endorsement'], true)
            && (! $id || $l->subject_id === null || ($l->subject_type === $type && $l->subject_id === $id))
            && preg_match($re.'i', $l->coverage) && (! $not || ! preg_match($not.'i', $l->coverage)))->values();
    }

    private function policiesCovering(string $type, string $id, array $kinds): Collection
    {
        $pids = $this->lines->where('subject_type', $type)->where('subject_id', $id)->pluck('policy_id')->unique();

        return $this->policies->only($pids->all())->whereIn('kind', $kinds);
    }

    /** Policies insuring a person: named on the policy or on one of its lines. */
    private function policiesFor(string $personId): Collection
    {
        $viaLines = $this->lines->where('subject_type', 'person')->where('subject_id', $personId)->pluck('policy_id')->unique()->all();

        return $this->policies->filter(fn ($p) => in_array($p->id, $viaLines, true)
            || collect(json_decode((string) $p->insured, true) ?: [])->contains(fn ($i) => is_array($i) && ($i['person_id'] ?? null) === $personId));
    }

    /** A person's death benefit on a policy: their own coverage line on a shared policy, else the face amount. */
    private function personFace(object $p, string $personId): string
    {
        $own = $this->lines->where('policy_id', $p->id)->where('subject_type', 'person')->where('subject_id', $personId)->where('line_kind', 'coverage')
            ->first(fn ($l) => preg_match('/death|life benefit|basic life|voluntary|spouse|child/i', $l->coverage) && $l->limit_amount !== null);

        return Dec::norm((string) ($own->limit_amount ?? $p->face_amount ?? '0'));
    }

    private function cell(Collection $ls, string $empty = 'gap'): array
    {
        if ($ls->isEmpty()) {
            return ['status' => $empty];
        }
        $limit = $this->max($ls);
        $ded = $ls->filter(fn ($l) => $l->deductible !== null)->map(fn ($l) => Dec::norm((string) $l->deductible))->sort(fn ($a, $b) => Dec::cmp($a, $b))->first();
        $text = $ls->first(fn ($l) => $l->limit_text !== null && $l->limit_text !== '')?->limit_text;
        $refs = $this->refs($this->policies->only($ls->pluck('policy_id')->unique()->all()));
        // A line with no amount and no text says only that the coverage exists.
        $status = $limit === null && $text === null && $ded === null && $ls->count() === 1 && $ls->first()->coverage === 'Covered item' ? 'review' : 'covered';

        return array_filter(['status' => $status, 'limit' => $limit, 'deductible' => $ded, 'text' => $limit === null ? $text : null, 'policies' => $refs], fn ($v) => $v !== null);
    }

    private function policyCell(Collection $policies): array
    {
        $face = $policies->filter(fn ($p) => $p->face_amount !== null)->map(fn ($p) => Dec::norm((string) $p->face_amount))->sort(fn ($a, $b) => Dec::cmp($b, $a))->first();

        return array_filter(['status' => 'covered', 'limit' => $face, 'text' => $face ? null : $policies->first()->carrier, 'policies' => $this->refs($policies)], fn ($v) => $v !== null);
    }

    private function refs(Collection $policies): array
    {
        return $policies->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'starts' => $p->term_start && $p->term_start > $this->today ? $p->term_start : null])->values()->all();
    }

    private function max(Collection $ls): ?string
    {
        return $ls->filter(fn ($l) => $l->limit_amount !== null)->map(fn ($l) => Dec::norm((string) $l->limit_amount))->sort(fn ($a, $b) => Dec::cmp($b, $a))->first();
    }

    private function netWorth(): ?string
    {
        if (! $this->ctx->canAny('ledger')) {
            return null;
        }
        try {
            return app(NetWorthService::class)->compute($this->ctx)['net_worth'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function rec(string $priority, string $area, string $title, string $detail, ?array $subject = null, ?string $policyId = null, ?array $cell = null): void
    {
        // Stable across runs so an exclusion sticks: the area, the finding's wording and what it is about.
        $key = substr(hash('sha256', $area.'|'.preg_replace('/\d[\d,.]*/', '#', $title).'|'.($subject['id'] ?? $policyId ?? '')), 0, 24);
        $this->recs[] = array_filter(['key' => $key, 'priority' => $priority, 'area' => $area, 'title' => $title, 'detail' => $detail, 'subject' => $subject, 'policy_id' => $policyId, 'cell' => $cell], fn ($v) => $v !== null);
    }

    public const DISMISS_KIND = 'insurance_recommendation';

    public const DISMISS_PREFIX = 'insurance_rec:';

    /** FEMA zones: A* and V* are special flood hazard areas; B, C and shaded X (X500) are moderate; X is minimal. */
    public static function floodRisk(?string $risk, ?string $zone): ?string
    {
        if ($risk) {
            return $risk;
        }
        $z = strtoupper(trim((string) $zone));

        return match (true) {
            $z === '' => null,
            (bool) preg_match('/^(A|V)/', $z) => 'high',
            in_array($z, ['B', 'X500', 'X SHADED', 'SHADED X', '0.2 PCT ANNUAL CHANCE'], true) => 'moderate',
            in_array($z, ['C', 'X', 'D'], true) => $z === 'D' ? null : 'minimal',
            default => null,
        };
    }

    /** Exclude a recommendation for the household (or bring it back). */
    public function dismiss(string $key, ?string $note, bool $restore = false): void
    {
        $all = $this->build();
        $rec = collect([...$all['recommendations'], ...$all['excluded']])->firstWhere('key', $key) ?? throw ApiError::notFound();
        $scope = $this->scopeFor($rec);
        if (! $scope) {
            throw ApiError::forbidden('You cannot change insurance recommendations.');
        }
        $dedup = self::DISMISS_PREFIX.$key;
        $row = DB::table('review_items')->where('workspace_id', $this->ctx->workspace->id)->where('dedup_key', $dedup)->first();
        $vals = ['status' => $restore ? 'resolved' : 'dismissed', 'resolved_by' => $this->ctx->user->id, 'resolved_at' => now(), 'archived_at' => $restore ? now() : null,
            'resolution' => json_encode(['note' => $note ? mb_substr($note, 0, 200) : null]), 'title' => mb_substr($rec['title'], 0, 255), 'updated_at' => now(), 'updated_by' => $this->ctx->user->id];
        $id = $row->id ?? (string) Str::ulid();
        if ($row) {
            DB::table('review_items')->where('id', $row->id)->update($vals + ['edit_version' => $row->edit_version + 1]);
        } elseif (! $restore) {
            DB::table('review_items')->insert($vals + ['id' => $id, 'workspace_id' => $this->ctx->workspace->id, 'scope_id' => $scope,
                'domain' => 'insurance', 'kind' => self::DISMISS_KIND, 'subject_type' => $rec['subject']['type'] ?? null, 'subject_id' => $rec['subject']['id'] ?? null,
                'reason' => mb_substr($rec['detail'], 0, 2000), 'severity' => $rec['priority'] === 'high' ? 'high' : 'normal', 'dedup_key' => $dedup,
                'created_by' => $this->ctx->user->id, 'created_at' => now(), 'edit_version' => 1]);
        }
        Audit::log($restore ? 'insurance.recommendation_restored' : 'insurance.recommendation_excluded', 'review_item', $id, ['key' => $key], scopeId: $scope);
    }

    private function scopeFor(array $rec): ?string
    {
        $writable = $this->ctx->scopeIds('insurance', 'write');
        $subjectScope = match ($rec['subject']['type'] ?? null) {
            'property' => DB::table('properties')->where('id', $rec['subject']['id'])->value('scope_id'),
            'asset' => DB::table('assets')->where('id', $rec['subject']['id'])->value('scope_id'),
            'person' => DB::table('persons')->where('id', $rec['subject']['id'])->value('scope_id'),
            'entity' => DB::table('legal_entities')->where('id', $rec['subject']['id'])->value('scope_id'),
            default => isset($rec['policy_id']) ? $this->policies[$rec['policy_id']]->scope_id ?? null : null,
        };

        return $subjectScope && in_array($subjectScope, $writable, true) ? $subjectScope : ($writable[0] ?? null);
    }
}
