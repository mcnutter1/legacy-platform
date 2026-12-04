<?php

namespace App\Http\Controllers\Api;

use App\Jobs\JobService;
use App\Resources\ResourceService;
use App\Services\NetWorthService;
use App\Services\RealEstate\CostBasis;
use App\Services\RealEstate\CountyRecordsService;
use App\Services\RealEstate\Depreciation;
use App\Services\RealEstate\HomeSystemService;
use App\Services\RealEstate\PropertyLookupService;
use App\Services\RealEstate\PropertyTaxPayments;
use App\Services\RealEstate\PropertyTaxService;
use App\Services\RealEstate\RentalUse;
use App\Services\TitleService;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Property public-record lookups, loans secured by property/vehicles/boats, and valuation review. */
class PropertyController extends ApiController
{
    private const COLLATERAL = ['property' => 'properties', 'asset' => 'assets'];

    public function lookup(Request $r): JsonResponse
    {
        $key = 'property-lookup:'.$this->ctx()->user->id;
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw new ApiError('rate_limited', 'Too many lookups. Try again in a minute.', 429);
        }
        RateLimiter::hit($key, 60);

        return $this->ok((new PropertyLookupService($this->ctx()))->lookup($r->only(['address', 'mun_code', 'block', 'lot', 'qualifier'])));
    }

    public function applyPublicRecords(Request $r, string $property): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('properties', $property, 'write');
        $res = (new PropertyLookupService($this->ctx()))->apply($row, $r->only(['address', 'mun_code', 'block', 'lot', 'qualifier']), $r->input('pin'));

        return $this->ok($res);
    }

    /** Value, secured loans, equity and loan-to-value for a property or a titled asset (vehicle, boat, …). */
    public function financing(string $type, string $id): JsonResponse
    {
        $table = self::COLLATERAL[$type] ?? throw ApiError::notFound();
        $ctx = $this->ctx();
        $subject = (new ResourceService($ctx))->find($table, $id);
        $today = now()->toDateString();
        [$value, $method, $asOf] = app(NetWorthService::class)->valuation($type, $id, $today);
        if ($value === null && $type === 'property' && $subject->purchase_price) {
            [$value, $method, $asOf] = [Dec::norm($subject->purchase_price), 'purchase price', $subject->acquired_on];
        } elseif ($value === null && $type === 'asset' && $subject->cost) {
            [$value, $method, $asOf] = [Dec::norm($subject->cost), 'cost', $subject->acquired_on];
        }
        $loans = $ctx->canAny('debt')
            ? $ctx->constrain(DB::table('liabilities'), 'debt', 'read')->where('collateral_type', $type)->where('collateral_id', $id)->whereNull('archived_at')
                ->orderBy('name')->get(['id', 'name', 'kind', 'lender', 'current_balance', 'balance_as_of', 'interest_rate', 'payment_amount', 'maturity_on', 'status', 'edit_version'])
            : collect();
        $debt = '0';
        foreach ($loans as $l) {
            if ($l->status === 'active' && $l->current_balance !== null) {
                $debt = Dec::add($debt, Dec::norm($l->current_balance));
            }
        }
        $pending = DB::table('valuations')->where('workspace_id', $ctx->workspace->id)->where('subject_type', $type)->where('subject_id', $id)
            ->where('status', 'proposed')->whereNull('archived_at')->count();

        return $this->ok([
            'subject' => ['type' => $type, 'id' => $id, 'name' => $subject->name],
            'value' => $value, 'value_method' => $method, 'value_as_of' => $asOf, 'proposed_valuations' => $pending,
            'assessed_total' => $type === 'property' && $subject->assessed_total !== null ? Dec::norm($subject->assessed_total) : null,
            'loans' => $loans->map(fn ($l) => (array) $l + ['current_balance' => $l->current_balance !== null ? Dec::norm($l->current_balance) : null])->values(),
            'loans_visible' => $ctx->canAny('debt'),
            'total_debt' => $debt,
            'equity' => $value !== null ? Dec::sub($value, $debt) : null,
            'loan_to_value' => $value !== null && Dec::cmp($value, '0') > 0 ? Dec::div($debt, $value, 4) : null,
        ]);
    }

    /** Property › Depreciation: basis, components with this year's amount, and the year-by-year schedule. */
    public function depreciation(Request $r, string $property): JsonResponse
    {
        $p = DB::table('properties')->find((new ResourceService($this->ctx()))->find('properties', $property)->id);
        $year = max(1990, min(2100, (int) ($r->query('year') ?: now()->year)));
        $d = Depreciation::forYear($p, $year);
        $starts = array_map(fn ($c) => (int) substr($c['placed_in_service_on'], 0, 4), $d['components']);
        $from = $starts ? min(min($starts), $year - 1) : $year - 1;

        return $this->ok($d + ['year' => $year, 'property_id' => $p->id,
            'excluded' => DB::table('property_improvements')->where('property_id', $p->id)->whereNull('archived_at')->where('depreciate', false)->orderBy('placed_in_service_on')
                ->get(['id', 'edit_version', 'description', 'project', 'kind', 'placed_in_service_on', 'cost'])->map(fn ($i) => ['cost' => Dec::norm($i->cost), 'edit_version' => (int) $i->edit_version] + (array) $i)->values(),
            'basis' => ['purchase_price' => $p->purchase_price, 'closing_costs' => $p->closing_costs, 'land_value' => $p->land_value, 'building_value' => $p->building_value,
                'placed_in_service_on' => $p->placed_in_service_on, 'recovery_years' => $p->recovery_years, 'prior_depreciation' => $p->prior_depreciation,
                'converted_to_rental_on' => $p->converted_to_rental_on, 'fmv_at_conversion' => $p->fmv_at_conversion, 'edit_version' => (int) $p->edit_version],
            'suggested_split' => Depreciation::suggestedSplit($p),
            'schedule' => Depreciation::schedule($p, max($from, $year - 15), $year + 10)]);
    }

    /** Adjusted cost basis: purchase + closing costs + improvements − depreciation, and the gain at today's value. */
    public function basis(string $property): JsonResponse
    {
        return $this->ok((new CostBasis($this->ctx()))->for($property));
    }

    /** The home inventory: systems & fixtures with life, warranty, service and replacement cost against the policy limits. */
    public function systems(string $property): JsonResponse
    {
        return $this->ok((new HomeSystemService($this->ctx()))->inventory($property));
    }

    /** Day counts for the vacation-home tests (IRC 280A) and rental income for a year, from stays and the use log. */
    public function rentalUse(Request $r, string $property): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('properties', $property);
        $year = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));
        $u = RentalUse::year(DB::table('properties')->find($row->id), $year);
        $days = $u['days'];
        $threshold = max(14, intdiv($days['rental'], 10));

        return $this->ok(['year' => $year, 'days' => $days, 'rents' => Dec::round($u['rents'], 2), 'platform_fees' => Dec::round($u['platform_fees'], 2),
            'guest_stays' => $u['guest_stays'], 'income_stays' => $u['income_stays'],
            'use_ratio' => $days['rental'] + $days['personal'] > 0 ? round($days['rental'] / ($days['rental'] + $days['personal']), 6) : null,
            'residence_threshold' => $threshold, 'used_as_residence' => $days['personal'] > $threshold]);
    }

    /** Pull bills, balances and payments from the property's municipal tax portal now. */
    public function syncTaxPortal(string $property): JsonResponse
    {
        $ctx = $this->ctx();
        $key = 'tax-portal:'.$ctx->user->id;
        if (RateLimiter::tooManyAttempts($key, 6)) {
            throw new ApiError('rate_limited', 'Too many refreshes. Try again in a minute.', 429);
        }
        RateLimiter::hit($key, 60);
        $row = (new ResourceService($ctx))->find('properties', $property, 'write');
        // The scheduled refresh runs as the member who last refreshed it by hand.
        DB::table('properties')->where('id', $row->id)->update(['tax_portal_membership_id' => $ctx->membership->id]);
        $started = now();
        $jobs = app(JobService::class);
        try {
            $res = (new PropertyTaxService($ctx))->syncPortal($row);
        } catch (\Throwable $e) {
            $jobs->recordInline($ctx, 'property.tax_portal', ['property_id' => $row->id], 'property', $row->id, $row->scope_id, $started, null, $e->getMessage());
            throw $e;
        }
        $jobs->recordInline($ctx, 'property.tax_portal', ['property_id' => $row->id], 'property', $row->id, $row->scope_id, $started, $res);

        return $this->ok($res);
    }

    /** Each installment as the collector (portal), the bank (Monarch) and any mortgage escrow see it. */
    public function taxPayments(string $property): JsonResponse
    {
        return $this->ok((new PropertyTaxPayments($this->ctx()))->status($property));
    }

    public function payTaxInstallment(Request $r, string $installment): JsonResponse
    {
        $d = $this->validated($r, ['paid_on' => 'required|date_format:Y-m-d', 'amount' => 'required|string|max:24']);

        return $this->ok((new PropertyTaxService($this->ctx()))->pay($installment, $d['paid_on'], $d['amount']));
    }

    /** Project NJ quarterly installments for a year from the prior year's levy on file. */
    public function projectTaxes(Request $r, string $property): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('properties', $property, 'write');
        $year = (int) $r->input('tax_year', now()->format('Y'));
        if ($year < 2000 || $year > (int) now()->format('Y') + 1) {
            throw new ApiError('validation_failed', 'Choose a tax year from 2000 to next year.', 422);
        }
        $prior = DB::table('property_tax_years')->where('property_id', $row->id)->where('tax_year', $year - 1)->whereNull('archived_at')->value('tax_amount')
            ?? ($year - 1 === (int) now()->format('Y') - 1 ? $row->annual_property_tax : null);
        if ($prior === null || Dec::cmp(Dec::norm($prior), '0') <= 0) {
            throw ApiError::unsupported('Enter the '.($year - 1).' tax amount (Assessments & property tax) before projecting installments.');
        }
        $n = DB::transaction(fn () => (new PropertyTaxService($this->ctx()))->projectInstallments($row, $year, Dec::norm($prior)));

        return $this->ok(['created' => $n, 'tax_year' => $year]);
    }

    public function title(string $type, string $id): JsonResponse
    {
        return $this->ok((new TitleService($this->ctx()))->current($type, $id));
    }

    public function setTitle(Request $r, string $type, string $id): JsonResponse
    {
        return $this->ok((new TitleService($this->ctx()))->set($type, $id, $r->only(['title_form', 'effective_from', 'owners', 'evidence_document_id'])));
    }

    public function countyRecords(string $property): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('properties', $property, 'write');
        if (! CountyRecordsService::supports($row)) {
            throw ApiError::unsupported('County tax cards are integrated for Monmouth and Ocean County parcels with a municipality code, block and lot. Look up public records first.');
        }
        $job = app(JobService::class)->enqueue($this->ctx(), 'property.county_records', ['property_id' => $row->id], 'property', $row->id, $row->scope_id);

        return $this->accepted($job->present());
    }

    public function comps(string $property): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('properties', $property);

        return $this->ok((new PropertyLookupService($this->ctx()))->comps($row));
    }

    /** Start a purchase scenario from a public-records lookup (or blank when no address is given). */
    public function createScenario(Request $r): JsonResponse
    {
        $d = $this->validated($r, ['name' => 'required|string|max:160', 'use' => 'required|in:personal,second_home,long_term_rental,short_term_rental,mixed',
            'scope_id' => 'nullable|ulid', 'price' => 'nullable|numeric|min:0|max:1000000000', 'pin' => 'nullable|string|max:40', 'listing_url' => 'nullable|string|max:500']);
        $q = $r->only(['address', 'mun_code', 'block', 'lot', 'qualifier']);
        $ctx = $this->ctx();
        $facts = null;
        if (array_filter($q)) {
            $this->limitLookups();
            $facts = (new PropertyLookupService($ctx))->scenarioFacts($q, $d['pin'] ?? null);
        }
        $rs = new ResourceService($ctx);
        $price = $d['price'] ?? ($facts['fields']['estimated_value'] ?? null);
        $row = DB::transaction(function () use ($rs, $d, $facts, $price) {
            $row = $rs->create('property_scenarios', array_filter(['name' => $d['name'], 'use' => $d['use'], 'status' => 'exploring', 'scope_id' => $d['scope_id'] ?? null,
                'price' => $price !== null ? (string) $price : null, 'listing_url' => $d['listing_url'] ?? null], fn ($v) => $v !== null));
            if ($facts) {
                DB::table('property_scenarios')->where('id', $row->id)->update($facts['fields'] + ['updated_at' => now()]);
            }

            return $row;
        });
        Audit::log('property_scenario.created', 'property_scenario', $row->id, ['from_lookup' => (bool) $facts], scopeId: $row->scope_id);

        return $this->ok(['id' => $row->id, 'links' => $facts['links'] ?? [], 'sources' => $facts['sources'] ?? []]);
    }

    /** Refresh a scenario's public-record facts (address, parcel, assessment, tax, last sale) from a new lookup. */
    public function scenarioRecords(Request $r, string $scenario): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('property_scenarios', $scenario, 'write');
        $this->limitLookups();
        $facts = (new PropertyLookupService($this->ctx()))->scenarioFacts($r->only(['address', 'mun_code', 'block', 'lot', 'qualifier']), $r->input('pin'));
        DB::table('property_scenarios')->where('id', $row->id)->update($facts['fields'] + ['edit_version' => $row->edit_version + 1, 'updated_by' => $this->ctx()->user->id, 'updated_at' => now()]);

        return $this->ok(['updated_fields' => array_keys($facts['fields']), 'links' => $facts['links'], 'sources' => $facts['sources']]);
    }

    public function scenarioComps(string $scenario): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('property_scenarios', $scenario);

        return $this->ok((new PropertyLookupService($this->ctx()))->comps($row));
    }

    /** The purchase closed: create the owned property from the scenario and link them. Financing is added on Debts. */
    public function purchaseScenario(Request $r, string $scenario): JsonResponse
    {
        $d = $this->validated($r, ['acquired_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'purchase_price' => 'required|numeric|min:0|max:1000000000',
            'closing_costs' => 'nullable|numeric|min:0|max:100000000']);
        $ctx = $this->ctx();
        $rs = new ResourceService($ctx);
        $s = $rs->find('property_scenarios', $scenario, 'write');
        if ($s->property_id) {
            throw new ApiError('conflict', 'This scenario is already linked to a property.', 409);
        }
        $kind = ['personal' => 'primary', 'second_home' => 'second_home', 'long_term_rental' => 'rental_ltr', 'short_term_rental' => 'rental_str', 'mixed' => 'mixed'][$s->use] ?? 'primary';
        $id = DB::transaction(function () use ($rs, $s, $d, $kind, $ctx) {
            $p = $rs->create('properties', array_filter(['name' => $s->name, 'kind' => $kind, 'status' => 'owned', 'scope_id' => $s->scope_id,
                'address_line' => $s->address_line, 'city' => $s->city, 'state' => $s->state, 'postal_code' => $s->postal_code, 'acquired_on' => $d['acquired_on'],
                'purchase_price' => (string) $d['purchase_price'], 'closing_costs' => isset($d['closing_costs']) ? (string) $d['closing_costs'] : null], fn ($v) => $v !== null && $v !== ''));
            $copy = [];
            foreach (['normalized_address', 'county', 'municipality', 'mun_code', 'block', 'lot', 'qualifier', 'parcel_pin', 'latitude', 'longitude', 'property_class', 'year_built',
                'living_area_sqft', 'lot_acres', 'assessed_land', 'assessed_improvement', 'assessed_total', 'annual_property_tax', 'records_source', 'records_refreshed_at'] as $c) {
                if ($s->{$c} !== null) {
                    $copy[$c] = $s->{$c};
                }
            }
            if ($copy) {
                DB::table('properties')->where('id', $p->id)->update($copy);
            }
            DB::table('property_scenarios')->where('id', $s->id)->update(['status' => 'purchased', 'property_id' => $p->id, 'edit_version' => $s->edit_version + 1,
                'updated_by' => $ctx->user->id, 'updated_at' => now()]);

            return $p->id;
        });
        Audit::log('property_scenario.purchased', 'property_scenario', $s->id, ['property_id' => $id], scopeId: $s->scope_id);

        return $this->ok(['property_id' => $id]);
    }

    private function limitLookups(): void
    {
        $key = 'property-lookup:'.$this->ctx()->user->id;
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw new ApiError('rate_limited', 'Too many lookups. Try again in a minute.', 429);
        }
        RateLimiter::hit($key, 60);
    }

    private const ESTIMATE_SOURCES = [
        'zillow' => ['Zillow Zestimate', 'model'], 'redfin' => ['Redfin Estimate', 'model'], 'realtor' => ['Realtor.com estimate', 'model'],
        'appraisal' => ['Appraisal', 'appraisal'], 'broker' => ['Broker price opinion', 'comps'], 'public_records_comps' => ['NJ tax-list comparable sales', 'comps'],
        'own' => ['Owner estimate', 'owner_override'], 'other' => ['Other source', 'model'],
    ];

    /** Record a value seen elsewhere (Zillow, Redfin, an appraisal…) with its source; optionally use it as the current value. */
    public function recordEstimate(Request $r, string $type, string $id): JsonResponse
    {
        $table = self::COLLATERAL[$type] ?? throw ApiError::notFound();
        $ctx = $this->ctx();
        $subject = (new ResourceService($ctx))->find($table, $id);
        if (! $ctx->can('assets', 'write', $subject->scope_id)) {
            throw ApiError::forbidden();
        }
        $d = $this->validated($r, ['source' => 'required|in:'.implode(',', array_keys(self::ESTIMATE_SOURCES)), 'value' => 'required|string|max:24', 'low' => 'nullable|string|max:24',
            'high' => 'nullable|string|max:24', 'as_of' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'url' => 'nullable|url:https|max:500', 'note' => 'nullable|string|max:1000',
            'accept' => 'nullable|boolean', 'source_label' => 'nullable|string|max:80', 'purpose' => 'nullable|in:market,replacement,insurance']);
        $num = fn ($v) => $v === null || $v === '' ? null : Dec::tryNorm(str_replace([',', '$', ' '], '', (string) $v));
        [$value, $low, $high] = [$num($d['value']), $num($d['low'] ?? null), $num($d['high'] ?? null)];
        if ($value === null || Dec::cmp($value, '0') <= 0 || ($low && Dec::cmp($low, $value) > 0) || ($high && Dec::cmp($high, $value) < 0)) {
            throw new ApiError('validation_failed', 'Enter a positive value (and a range that brackets it).', 422);
        }
        [$label, $method] = self::ESTIMATE_SOURCES[$d['source']];
        $label = $d['source'] === 'other' && ! empty($d['source_label']) ? mb_substr($d['source_label'], 0, 80) : $label;
        $accept = (bool) ($d['accept'] ?? false);
        $vid = (string) Str::ulid();
        DB::table('valuations')->insert([
            'id' => $vid, 'workspace_id' => $ctx->workspace->id, 'scope_id' => $subject->scope_id, 'subject_type' => $type, 'subject_id' => $subject->id,
            'purpose' => $d['purpose'] ?? 'market', 'value' => $value, 'low' => $low, 'high' => $high, 'currency' => 'USD', 'as_of' => $d['as_of'] ?? now()->toDateString(),
            'method' => $method, 'source' => $label.' (entered by '.$ctx->user->name.')', 'status' => $accept ? 'accepted' : 'proposed',
            'accepted_by' => $accept ? $ctx->user->id : null, 'accepted_at' => $accept ? now() : null,
            'rationale' => trim(($d['note'] ?? '').(! empty($d['url']) ? "\nSource: ".$d['url'] : '')) ?: null,
            'created_by' => $ctx->user->id, 'updated_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
        ]);
        Audit::log('valuation.recorded', 'valuation', $vid, ['source' => $d['source'], 'purpose' => $d['purpose'] ?? 'market', 'accepted' => $accept], scopeId: $subject->scope_id);

        return $this->ok(['valuation_id' => $vid, 'status' => $accept ? 'accepted' : 'proposed'], 201);
    }

    public function decideValuation(Request $r, string $valuation): JsonResponse
    {
        $row = (new ResourceService($this->ctx()))->find('valuations', $valuation, 'write');
        $decision = $r->input('decision');
        if (! in_array($decision, ['accept', 'reject'], true)) {
            throw new ApiError('validation_failed', 'Decision must be accept or reject.', 422);
        }
        if ($row->status !== 'proposed') {
            throw ApiError::conflict('Only proposed valuations can be decided.');
        }
        $status = $decision === 'accept' ? 'accepted' : 'rejected';
        DB::table('valuations')->where('id', $row->id)->update(['status' => $status, 'accepted_by' => $status === 'accepted' ? $this->ctx()->user->id : null,
            'accepted_at' => $status === 'accepted' ? now() : null, 'edit_version' => $row->edit_version + 1, 'updated_by' => $this->ctx()->user->id, 'updated_at' => now()]);
        Audit::log('valuation.'.$status, 'valuation', $row->id, ['subject_type' => $row->subject_type], scopeId: $row->scope_id);

        return $this->ok(['status' => $status]);
    }
}
