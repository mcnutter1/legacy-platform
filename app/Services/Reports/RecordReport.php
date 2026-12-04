<?php

namespace App\Services\Reports;

use App\Resources\Options;
use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Services\ClaimService;
use App\Services\NetWorthService;
use App\Services\RealEstate\CostBasis;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * A printable PDF dossier of one property, asset, business or employment: its fields grouped by topic, then its
 * related records (key documents, owners, loans, coverage, valuations, improvements, roles…). Every read goes through
 * ResourceService, so the report shows exactly what the reader may see on screen.
 */
final class RecordReport
{
    private const ROW_LIMIT = 100;

    /** subject => [resource type, polymorphic subject name, field groups, related sections]. */
    private const SUBJECTS = [
        'property' => ['type' => 'properties', 'poly' => 'property', 'groups' => [
            'Overview' => ['kind', 'status', 'acquired_on', 'purchase_price', 'closing_costs', 'entity_id', 'year_built', 'living_area_sqft', 'lot_acres', 'property_class'],
            'Location' => ['normalized_address', 'address_line', 'city', 'state', 'postal_code', 'country', 'county', 'municipality', 'block', 'lot', 'qualifier', 'parcel_pin', 'flood_zone', 'flood_risk'],
            'Public record' => ['assessed_land', 'assessed_improvement', 'assessed_total', 'annual_property_tax', 'deed_book', 'deed_page', 'deed_date', 'last_sale_price'],
            'Rental & depreciation' => ['placed_in_service_on', 'land_value', 'building_value', 'recovery_years', 'depreciation_method', 'prior_depreciation', 'converted_to_rental_on',
                'fmv_at_conversion', 'rental_allocation_method', 'active_participation', 'material_participation'],
        ], 'sections' => [
            ['Key documents', 'property_documents', ['property_id' => '@'], ['kind', 'label', 'number', 'issuing_authority', 'issued_on', 'expires_on', 'status']],
            ['Recorded instruments', 'recorded_instruments', ['property_id' => '@'], ['kind', 'recorded_on', 'book', 'page', 'instrument_number', 'consideration']],
            ['Owners', 'ownership_interests', 'subject', ['owner_id', 'fraction', 'basis', 'title_form', 'effective_from']],
            ['Loans', 'liabilities', 'collateral', ['name', 'lender', 'original_principal', 'current_balance', 'interest_rate', 'payment_amount', 'maturity_on']],
            ['Insurance coverage', 'policy_coverages', 'subject', ['policy_id', 'coverage', 'limit_amount', 'deductible', 'valuation_basis']],
            ['Valuations', 'valuations', 'subject', ['as_of', 'purpose', 'value', 'method', 'source']],
            ['Improvements', 'property_improvements', ['property_id' => '@'], ['placed_in_service_on', 'project', 'description', 'contractor_id', 'cost'], 'cost'],
            ['Property taxes', 'property_tax_years', ['property_id' => '@'], ['tax_year', 'assessed_land', 'assessed_improvement', 'assessed_total', 'tax_amount']],
            ['Expenses by year', 'expenses', 'summary', []],
            ['Documents', 'documents', 'links', []],
        ]],
        'asset' => ['type' => 'assets', 'poly' => 'asset', 'groups' => [
            'Overview' => ['kind', 'status', 'acquired_on', 'cost', 'currency', 'liquidity', 'entity_id', 'disposed_on', 'disposal_amount', 'unfunded_commitment'],
        ], 'sections' => [
            ['Key documents', 'asset_documents', ['asset_id' => '@'], ['kind', 'label', 'number', 'issuing_authority', 'issued_on', 'expires_on', 'status']],
            ['Owners', 'ownership_interests', 'subject', ['owner_id', 'fraction', 'basis', 'title_form', 'effective_from']],
            ['Loans', 'liabilities', 'collateral', ['name', 'lender', 'original_principal', 'current_balance', 'interest_rate', 'payment_amount', 'maturity_on']],
            ['Insurance coverage', 'policy_coverages', 'subject', ['policy_id', 'coverage', 'limit_amount', 'deductible', 'valuation_basis']],
            ['Valuations', 'valuations', 'subject', ['as_of', 'purpose', 'value', 'method', 'source']],
            ['Documents', 'documents', 'links', []],
        ]],
        'business' => ['type' => 'legal_entities', 'poly' => 'entity', 'groups' => [
            'Overview' => ['kind', 'status', 'jurisdiction', 'formed_on', 'dissolved_on', 'tax_classification', 'fiscal_year_end', 'accounting_basis', 'registered_agent', 'ein_last4'],
        ], 'sections' => [
            ['Owners', 'ownership_interests', 'subject', ['owner_id', 'fraction', 'basis', 'interest_class', 'units', 'effective_from']],
            ['Management & control', 'control_roles', ['entity_id' => '@'], ['person_id', 'role', 'effective_from', 'effective_to']],
            ['Tax classification history', 'entity_classifications', ['entity_id' => '@'], ['classification', 'election_form', 'effective_from', 'effective_to']],
            ['Trust details', 'trust_details', ['entity_id' => '@'], ['trust_type', 'revocable', 'grantor_trust', 'governing_law', 'funding_status']],
            ['Compliance & filings', 'legal_obligations', ['entity_id' => '@'], ['title', 'kind', 'jurisdiction', 'due_on', 'recurrence', 'status']],
            ['Properties', 'properties', ['entity_id' => '@'], ['name', 'kind', 'city', 'state', 'acquired_on', 'purchase_price', 'status'], 'purchase_price'],
            ['Assets', 'assets', ['entity_id' => '@'], ['name', 'kind', 'acquired_on', 'cost', 'status'], 'cost'],
            ['Accounts', 'accounts', ['owner_entity_id' => '@'], ['name', 'institution', 'kind', 'opened_on', 'status']],
            ['Insurance coverage', 'policy_coverages', 'subject', ['policy_id', 'coverage', 'limit_amount', 'deductible']],
            ['Valuations', 'valuations', 'subject', ['as_of', 'purpose', 'value', 'method', 'source']],
            ['Documents', 'documents', 'links', []],
        ]],
        'employment' => ['type' => 'employments', 'poly' => 'employment', 'groups' => [
            'Overview' => ['person_id', 'kind', 'title', 'employer_entity_id', 'start_on', 'end_on', 'work_state'],
            'Compensation' => ['base_salary', 'bonus_target_pct', 'pay_frequency', 'retirement_deferral_pct', 'employer_match_pct', 'currency'],
        ], 'sections' => [
            ['Role & pay history', 'employment_roles', ['employment_id' => '@'], ['effective_on', 'title', 'level', 'department', 'base_salary', 'bonus_target_pct', 'change_reason']],
            ['Benefits', 'employment_benefits', ['employment_id' => '@'], ['kind', 'name', 'provider', 'coverage_level', 'employee_cost', 'employer_cost', 'cost_frequency']],
            ['Equity grants', 'equity_grants', ['employment_id' => '@'], ['company_name', 'grant_type', 'grant_date', 'units', 'strike_price', 'expiration_date', 'status']],
            ['Recent pay', 'payroll_snapshots', ['employment_id' => '@'], ['pay_date', 'run_kind', 'gross', 'net', 'status'], null, 26],
            ['Tax forms', 'tax_documents', ['employment_id' => '@'], ['tax_year', 'form', 'payer', 'status', 'corrected']],
            ['Documents', 'documents', 'links', []],
        ]],
        'policy' => ['type' => 'insurance_policies', 'poly' => 'policy', 'groups' => [
            'Overview' => ['kind', 'status', 'carrier', 'agent', 'policy_number_last4', 'owner_id', 'term_start', 'term_end', 'premium', 'premium_frequency', 'deductible', 'face_amount',
                'employer_sponsored', 'employment_id', 'carrier_rating'],
            'Cash value' => ['cash_value', 'cash_value_as_of', 'loan_balance', 'surrender_charge', 'cost_basis', 'credited_rate', 'guaranteed_rate'],
        ], 'sections' => [
            ['Coverage lines', 'policy_coverages', ['policy_id' => '@'], ['coverage', 'line_kind', 'subject_id', 'limit_amount', 'deductible', 'premium', 'valuation_basis']],
            ['Premium history', 'policy_premiums', ['policy_id' => '@'], ['period_year', 'amount', 'notes'], 'amount'],
            ['Claims', 'insurance_claims', ['policy_id' => '@'], ['loss_date', 'description', 'cause', 'stage', 'estimated_loss', 'paid_amount'], 'paid_amount'],
            ['Documents', 'documents', 'links', []],
        ]],
        'claim' => ['type' => 'insurance_claims', 'poly' => 'claim', 'groups' => [
            'Overview' => ['policy_id', 'property_id', 'asset_id', 'loss_date', 'reported_on', 'cause', 'claim_number', 'stage', 'closed_on'],
            'Adjusters & deductible' => ['adjuster', 'adjuster_contact', 'public_adjuster', 'public_adjuster_fee_pct', 'deductible', 'deductible_basis'],
        ], 'sections' => [
            ['Payout calculation', 'claim_math', 'claim', []],
            ['What was covered and what wasn’t', 'claim_items', ['claim_id' => '@'], ['category', 'description', 'claimed_amount', 'approved_amount', 'depreciation', 'decision', 'reason'], 'claimed_amount'],
            ['Contractor quotes', 'claim_quotes', ['claim_id' => '@'], ['contractor', 'trade', 'quoted_on', 'subtotal', 'tax', 'total', 'status'], 'total'],
            ['Payments', 'claim_payments', ['claim_id' => '@'], ['paid_on', 'kind', 'amount', 'payer', 'payee'], 'amount'],
            ['Timeline', 'claim_events', ['claim_id' => '@'], ['occurred_on', 'stage', 'title', 'notes']],
            ['Documents', 'documents', 'links', []],
        ]],
    ];

    /** System bookkeeping that means nothing on paper. */
    private const HIDDEN = ['latitude', 'longitude', 'records_source', 'mun_code', 'tax_portal_url', 'visibility', 'visibility_reason', 'source_roles', 'connection_id', 'external_ref'];

    private const LABELS = ['ein_last4' => 'EIN', 'living_area_sqft' => 'Living area (sq ft)', 'lot_acres' => 'Lot (acres)', 'placed_in_service_on' => 'Placed in service',
        'fmv_at_conversion' => 'FMV at conversion', 'normalized_address' => 'Address', 'address_line' => 'Street address', 'parcel_pin' => 'Parcel PIN', 'acquired_on' => 'Acquired',
        'issued_on' => 'Issued', 'expires_on' => 'Expires', 'recorded_on' => 'Recorded', 'effective_from' => 'From', 'effective_to' => 'To', 'effective_on' => 'Effective',
        'start_on' => 'Started', 'end_on' => 'Ended', 'formed_on' => 'Formed', 'dissolved_on' => 'Dissolved', 'disposed_on' => 'Disposed', 'opened_on' => 'Opened',
        'due_on' => 'Due', 'as_of' => 'As of', 'maturity_on' => 'Matures', 'incurred_on' => 'Date', 'pay_date' => 'Pay date', 'owner_id' => 'Owner', 'policy_id' => 'Policy',
        'contractor_id' => 'Contractor', 'person_id' => 'Person', 'employer_entity_id' => 'Employer entity', 'entity_id' => 'Held by entity', 'limit_amount' => 'Limit',
        'bonus_target_pct' => 'Bonus target', 'retirement_deferral_pct' => 'Retirement deferral', 'employer_match_pct' => 'Employer match', 'tax_year' => 'Year',
        'instrument_number' => 'Instrument no.', 'policy_number_last4' => 'Policy number (last 4)', 'claimed_amount' => 'Claimed', 'approved_amount' => 'Covered',
        'public_adjuster_fee_pct' => 'Public adjuster fee (%)', 'loss_date' => 'Date of loss', 'reported_on' => 'Reported', 'closed_on' => 'Closed', 'paid_on' => 'Paid',
        'occurred_on' => 'Date', 'quoted_on' => 'Quoted', 'period_year' => 'Year', 'estimated_loss' => 'Estimated loss', 'paid_amount' => 'Paid', 'subject_id' => 'Covers', 'number' => 'Number', 'recovery_years' => 'Recovery period (years)', 'run_kind' => 'Run'];

    private const NAMES = ['primary' => 'Primary residence', 'rental_ltr' => 'Long-term rental', 'rental_str' => 'Short-term rental', 'mixed' => 'Mixed use',
        'llc' => 'LLC', 's_corp' => 'S corporation', 'c_corp' => 'C corporation', 'sole_prop' => 'Sole proprietorship', 'w2' => 'W-2', 'k1_partner' => 'K-1 partner',
        'owners_title_policy' => "Owner's title policy", 'jtwros' => 'Joint with right of survivorship', 'SL-MM' => 'Straight line (mid-month)', 'RC' => 'Replacement cost',
        'ACV' => 'Actual cash value', 'hoa_documents' => 'HOA documents', 'iso' => 'ISO', 'nso' => 'NSO', 'rsu' => 'RSU', 'psu' => 'PSU', 'espp' => 'ESPP', 'hsa' => 'HSA', 'fsa' => 'FSA'];

    private readonly ResourceService $rs;

    private array $titles = [];

    public function __construct(private readonly AccessContext $ctx)
    {
        $this->rs = new ResourceService($ctx);
    }

    /** @return array{filename: string, pdf: string} */
    public function pdf(string $subject, string $id): array
    {
        $data = $this->build($subject, $id);
        $html = view('reports.record', ['r' => $data])->render();
        Audit::log('report.printed', self::SUBJECTS[$subject]['type'], $id, ['subject' => $subject], scopeId: $data['scope_id']);

        return ['filename' => Str::slug($data['title']).'-'.now()->format('Y-m-d').'.pdf', 'pdf' => app(ReportService::class)->pdf($html, true)];
    }

    public function build(string $subject, string $id): array
    {
        $cfg = self::SUBJECTS[$subject] ?? throw ApiError::notFound();
        $def = $this->rs->definition($cfg['type']);
        $row = $this->rs->present($def, $this->rs->find($cfg['type'], $id));
        $kind = (string) ($row['kind'] ?? '');
        $variantLabels = $def['variants']['kinds'][$kind] ?? [];
        $label = fn (string $f) => $variantLabels[$f] ?? $this->label($f);

        $used = ['name', 'employer_name', 'description', 'notes'];
        $groups = [];
        foreach ($cfg['groups'] as $title => $fields) {
            // The verified address already contains the street line.
            if (! empty($row['normalized_address'])) {
                $used[] = 'address_line';
                $fields = array_values(array_diff($fields, ['address_line']));
            }
            $groups[$title] = $this->pairs($def, $row, $fields, $label);
            $used = array_merge($used, $fields);
        }
        // Kind-specific fields (make/model, registration…) next, then anything else that has a value.
        if ($variantLabels) {
            $groups['Details'] = $this->pairs($def, $row, array_keys($variantLabels), $label);
            $used = array_merge($used, array_keys($variantLabels));
        }
        $rest = array_values(array_filter(array_keys($def['fields']), fn ($f) => ! in_array($f, $used, true) && ! $this->variantOnly($def, $f)));
        $groups['Other details'] = $this->pairs($def, $row, $rest, $label);

        $highlights = $this->highlights($subject, $id, $row);
        $sections = [];
        foreach ($cfg['sections'] as $s) {
            $sections[] = $this->section($s, $cfg['poly'], $id);
        }

        return [
            'subject' => $subject, 'scope_id' => $row['scope_id'] ?? null,
            'eyebrow' => match ($subject) {
                'property' => 'Real estate · '.$this->human((string) $row['kind']),
                'asset' => 'Asset · '.$this->human((string) $row['kind']),
                'business' => 'Business · '.$this->human((string) $row['kind']),
                'policy' => 'Insurance policy · '.$this->human((string) $row['kind']),
                'claim' => 'Insurance claim'.(! empty($row['cause']) ? ' · '.$this->human((string) $row['cause']) : ''),
                default => 'Employment · '.$this->human((string) ($row['kind'] ?? '')),
            },
            'title' => (string) ($row['name'] ?? $row['employer_name'] ?? $row['description'] ?? 'Record'),
            'subtitle' => $this->subtitle($subject, $row),
            'highlights' => $highlights,
            'groups' => array_filter($groups),
            'text' => array_filter([$subject === 'claim' ? 'Things to check' : '' => $subject === 'claim' ? implode("\n", array_column((new ClaimService($this->ctx))->worksheet($id)['warnings'], 'text')) : null,
                'Description' => $subject === 'claim' ? null : ($row['description'] ?? null), 'Notes' => is_string($row['notes'] ?? null) ? $row['notes'] : null]),
            'sections' => $sections,
            'workspace' => $this->ctx->workspace->name, 'printed_by' => $this->ctx->user->name, 'printed_at' => now()->format('M j, Y g:i A T'),
        ];
    }

    private function subtitle(string $subject, array $row): ?string
    {
        return match ($subject) {
            'property' => implode(' · ', array_filter([$row['normalized_address'] ?? implode(', ', array_filter([$row['city'] ?? null, $row['state'] ?? null])),
                ! empty($row['block']) ? 'Block '.$row['block'].' Lot '.($row['lot'] ?? '—') : null])) ?: null,
            'asset' => implode(' ', array_filter([$row['model_year'] ?? null, $row['make'] ?? null, $row['model'] ?? null])) ?: null,
            'employment' => implode(' · ', array_filter([$row['title'] ?? null, $this->ref('persons', $row['person_id'] ?? null)])) ?: null,
            'policy' => implode(' · ', array_filter([$row['carrier'] ?? null, ! empty($row['term_end']) ? 'Term ends '.$this->date($row['term_end']) : null])) ?: null,
            'claim' => implode(' · ', array_filter([$this->ref('insurance_policies', $row['policy_id'] ?? null), 'Loss on '.$this->date($row['loss_date'] ?? null)])) ?: null,
            default => implode(' · ', array_filter([$row['jurisdiction'] ?? null, isset($row['formed_on']) ? 'Formed '.$this->date($row['formed_on']) : null])) ?: null,
        };
    }

    /** Headline figures across the top of the first page. */
    private function highlights(string $subject, string $id, array $row): array
    {
        $out = [];
        if ($subject === 'property') {
            $b = (new CostBasis($this->ctx))->for($id);
            $out = [['Purchase price', $this->money($b['purchase_price'])], ['Improvements', $this->money($b['improvements']).' ('.$b['improvement_count'].')'],
                ['Cost basis', $this->money($b['adjusted_basis'])], ['Current value', $this->money($b['value'])]];
            if (Dec::cmp((string) $b['depreciation'], '0') > 0) {
                array_splice($out, 2, 0, [['Depreciation through '.$b['depreciation_through'], $this->money($b['depreciation'])]]);
            }
        } elseif ($subject === 'asset') {
            [$value, , $asOf] = app(NetWorthService::class)->valuation('asset', $id, now()->toDateString());
            $out = [['Cost', $this->money($row['cost'] ?? null)], ['Acquired', $this->date($row['acquired_on'] ?? null)], ['Current value', $this->money($value)], ['Valued as of', $this->date($asOf)]];
        } elseif ($subject === 'claim') {
            $t = (new ClaimService($this->ctx))->worksheet($id)['totals'];
            $settled = $t['basis'] === 'breakdown' && Dec::isZero(Dec::norm($t['pending']));
            $out = [[$t['basis'] === 'breakdown' ? 'Claimed' : 'Quoted', $this->money($t['loss'])], ['Deductible', $this->money($t['deductible'])],
                [$settled ? 'Expected payout' : 'Potential payout', $this->money($settled ? $t['expected_payout'] : $t['potential_payout'])], ['Paid', $this->money($t['paid'])], ['Out of pocket', $this->money($t['out_of_pocket'])]];
        } elseif ($subject === 'policy') {
            $f = ['monthly' => '12', 'quarterly' => '4', 'semiannual' => '2'][$row['premium_frequency'] ?? ''] ?? '1';
            $out = [['Premium per year', isset($row['premium']) ? $this->money(Dec::mul(Dec::norm($row['premium']), $f)) : '—'], ['Deductible', $this->money($row['deductible'] ?? null)],
                ['Face amount', $this->money($row['face_amount'] ?? null)], ['Renews', $this->date($row['term_end'] ?? null)]];
        } elseif ($subject === 'employment') {
            $out = [['Base salary', $this->money($row['base_salary'] ?? null)], ['Bonus target', $this->percent($row['bonus_target_pct'] ?? null)],
                ['Started', $this->date($row['start_on'] ?? null)], ['Status', empty($row['end_on']) ? 'Current' : 'Ended '.$this->date($row['end_on'])]];
        } else {
            $out = [['Type', $this->human((string) $row['kind'])], ['Tax classification', $this->human((string) ($row['tax_classification'] ?? ''))], ['Formed', $this->date($row['formed_on'] ?? null)],
                ['Status', $this->human((string) ($row['status'] ?? ''))]];
        }

        return array_values(array_filter($out, fn ($p) => $p[1] !== '—' && $p[1] !== ''));
    }

    private function section(array $s, string $poly, string $id): array
    {
        [$title, $type, $filter, $cols] = $s;
        $total = $s[4] ?? null;
        $limit = $s[5] ?? self::ROW_LIMIT;
        if ($type === 'documents') {
            return $this->documents($title, $poly, $id);
        }
        if ($type === 'expenses') {
            return $this->expenses($title, $id);
        }
        if ($type === 'claim_math') {
            return $this->claimMath($title, $id);
        }
        $def = $this->rs->definition($type);
        $filter = match ($filter) {
            'subject' => ['subject_type' => $poly, 'subject_id' => $id],
            'collateral' => ['collateral_type' => $poly, 'collateral_id' => $id],
            default => array_map(fn ($v) => $v === '@' ? $id : $v, $filter),
        };
        $rows = $this->rows($type, $filter, $limit + 1);
        if ($type === 'policy_coverages') {
            // Fees, taxes and credits are premium lines, not coverage.
            $rows = array_values(array_filter($rows, fn ($r) => ! in_array($r['line_kind'] ?? null, ['fee', 'tax', 'credit'], true)));
        }
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $out = ['title' => $title, 'columns' => [], 'rows' => [], 'total' => null, 'more' => $more];
        foreach ($cols as $c) {
            $t = isset($def['fields'][$c]) ? Registry::field($def['fields'][$c])['type'] : 's';
            $out['columns'][] = ['label' => $this->label($c), 'num' => in_array($t, ['m', 'r', 'f', 'q', 'p', 'pct', 'i'], true), 'nowrap' => $t === 'd'];
        }
        foreach ($rows as $r) {
            $out['rows'][] = array_map(fn ($c) => $this->value($def, $c, $r), $cols);
        }
        if ($total && count($rows) > 1) {
            $sum = Dec::add('0', ...array_map(fn ($r) => (string) ($r[$total] ?? '0'), $rows));
            $out['total'] = array_map(fn ($c, $i) => $c === $total ? $this->money($sum) : ($i === 0 ? 'Total'.($more ? ' (shown)' : '') : ''), $cols, array_keys($cols));
        }

        return $out;
    }

    /** The claim worksheet: loss → not covered → limits → deductible → payout → fees → paid → out of pocket. */
    private function claimMath(string $title, string $id): array
    {
        $w = (new ClaimService($this->ctx))->worksheet($id);
        $t = $w['totals'];
        $rows = [[$t['basis'] === 'breakdown' ? 'Claimed (breakdown)' : ($t['basis'] === 'quotes' ? 'Contractor quotes' : 'Estimated loss'), $this->money($t['loss'])]];
        if ($t['basis'] === 'breakdown') {
            Dec::isZero(Dec::norm($t['not_covered'])) || $rows[] = ['Not covered', '−'.$this->money($t['not_covered'])];
            Dec::isZero(Dec::norm($t['pending'])) || $rows[] = ['Awaiting a decision', '−'.$this->money($t['pending'])];
            Dec::cmp(Dec::norm($t['covered']), Dec::norm($t['covered_after_limits'])) === 0 || $rows[] = ['Above coverage limits', '−'.$this->money(Dec::sub(Dec::norm($t['covered']), Dec::norm($t['covered_after_limits'])))];
            $rows[] = ['Covered', $this->money($t['covered_after_limits'])];
        }
        $rows[] = ['Deductible'.($w['deductible']['label'] ? ' ('.$w['deductible']['label'].')' : ''), '−'.$this->money($t['deductible'])];
        $rows[] = ['Expected payout', $this->money($t['expected_payout'])];
        Dec::isZero(Dec::norm($t['pending'])) || $rows[] = ['If the pending lines are approved', $this->money($t['potential_payout'])];
        Dec::isZero(Dec::norm($t['depreciation'])) || $rows[] = ['Recoverable depreciation (after repairs)', $this->money($t['depreciation'])];
        Dec::isZero(Dec::norm($t['public_adjuster_fee'])) || $rows[] = ['Public adjuster fee', '−'.$this->money($t['public_adjuster_fee'])];
        array_push($rows, ['Net to you', $this->money($t['net_recovery'])], ['Paid so far', $this->money($t['paid'])], ['Still to come', $this->money($t['outstanding'])], ['Out of pocket', $this->money($t['out_of_pocket'])]);

        return ['title' => $title, 'rows' => $rows, 'total' => null, 'more' => false, 'columns' => [['label' => 'Step', 'num' => false], ['label' => 'Amount', 'num' => true]]];
    }

    private function documents(string $title, string $poly, string $id): array
    {
        $links = $this->rows('document_links', ['subject_type' => $poly, 'subject_id' => $id], 200);
        $docDef = $this->rs->definition('documents');
        $rows = [];
        foreach ($links as $l) {
            try {
                $d = $this->rs->present($docDef, $this->rs->find('documents', (string) $l['document_id']));
            } catch (ApiError) {
                continue;
            }
            $rows[$d['id']] = [$d['title'], $this->human((string) ($d['doc_type'] ?? '')), $d['tax_year'] ? (string) $d['tax_year'] : '—', $this->human((string) ($l['role'] ?? '')) ?: '—',
                $this->date(substr((string) $d['created_at'], 0, 10))];
        }

        return ['title' => $title, 'rows' => array_values($rows), 'total' => null, 'more' => false,
            'columns' => array_map(fn ($c) => ['label' => $c, 'num' => false, 'nowrap' => $c === 'Added'], ['Title', 'Type', 'Tax year', 'Role', 'Added'])];
    }

    /** Property expenses for the last three years, totaled by category (the itemized list stays in the app). */
    private function expenses(string $title, string $propertyId): array
    {
        $def = $this->rs->definition('property_expenses');
        $from = (now()->year - 2).'-01-01';
        $rows = $this->rs->query($def)->toBase()->where('property_expenses.property_id', $propertyId)->whereNull('property_expenses.archived_at')
            ->where('property_expenses.incurred_on', '>=', $from)->get(['property_expenses.incurred_on', 'property_expenses.category', 'property_expenses.amount', 'property_expenses.treatment']);
        $groups = [];
        foreach ($rows as $r) {
            $k = substr((string) $r->incurred_on, 0, 4).'|'.$r->category.'|'.$r->treatment;
            $groups[$k] ??= ['count' => 0, 'total' => '0'];
            $groups[$k]['count']++;
            $groups[$k]['total'] = Dec::add($groups[$k]['total'], Dec::norm($r->amount));
        }
        uksort($groups, fn ($a, $b) => strcmp(substr($b, 0, 4), substr($a, 0, 4)) ?: Dec::cmp($groups[$b]['total'], $groups[$a]['total']));
        $out = [];
        foreach ($groups as $k => $g) {
            [$year, $cat, $treatment] = explode('|', $k);
            $out[] = [$year, $this->human($cat), $this->human($treatment), (string) $g['count'], $this->money($g['total'])];
        }

        return ['title' => $title, 'rows' => $out, 'total' => null, 'more' => false,
            'columns' => [['label' => 'Year', 'num' => false], ['label' => 'Category', 'num' => false], ['label' => 'Treatment', 'num' => false], ['label' => 'Items', 'num' => true], ['label' => 'Total', 'num' => true]]];
    }

    /** Visible rows of a related resource, presented (sensitive fields redacted) in the resource's own order. */
    private function rows(string $type, array $filter, int $limit): array
    {
        $def = $this->rs->definition($type);
        try {
            $page = $this->rs->list($type, ['filter' => $filter, 'limit' => min(200, $limit)]);
        } catch (ApiError) {
            return [];
        }

        return array_map(fn ($r) => $this->rs->present($def, $r), $page->items());
    }

    private function pairs(array $def, array $row, array $fields, callable $label): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (! isset($def['fields'][$f]) || in_array($f, self::HIDDEN, true) || str_starts_with($f, 'tax_portal_')) {
                continue;
            }
            $spec = Registry::field($def['fields'][$f]);
            if (in_array($spec['type'], ['j', 'dt'], true) || ($spec['type'] === 't' && in_array($f, ['notes', 'description'], true))) {
                continue;
            }
            $v = $this->value($def, $f, $row);
            if ($v !== '—') {
                $out[] = [$label($f), $v];
            }
        }

        return $out;
    }

    /** Field belongs to a different asset kind's controls (e.g. odometer on a painting). */
    private function variantOnly(array $def, string $field): bool
    {
        return in_array($field, $def['variants']['controls'] ?? [], true);
    }

    private function value(array $def, string $f, array $row): string
    {
        if (in_array($f, $row['_redacted'] ?? [], true)) {
            return '•••';
        }
        $v = $row[$f] ?? null;
        if ($v === null || $v === '') {
            return '—';
        }
        $spec = Registry::field($def['fields'][$f] ?? 's');
        if ($f === 'ein_last4') {
            return '••-•••'.$v;
        }
        if (($list = $def['options'][$f] ?? null) && isset(Options::LISTS[$list][$v])) {
            return (string) Options::LISTS[$list][$v];
        }

        return match ($spec['type']) {
            'm' => $this->money($v),
            'd' => $this->date($v),
            'r', 'f' => $this->percent($v),
            'b' => $v ? 'Yes' : 'No',
            'i' => number_format((int) $v),
            'q', 'p', 'pct' => rtrim(rtrim(number_format((float) $v, 4, '.', ','), '0'), '.'),
            'enum' => $this->human((string) $v),
            'ref' => $this->ref($spec['ref'], (string) $v),
            'poly' => $this->ref(Registry::SUBJECT_MAP[(string) ($row[preg_replace('/_id$/', '_type', $f)] ?? '')] ?? '', (string) $v),
            'j' => '—',
            default => (string) $v,
        };
    }

    /** Title of a referenced record the reader can see; hidden or missing records print as a dash. */
    private function ref(string $type, ?string $id): string
    {
        if (! $type || ! $id) {
            return '—';
        }

        return $this->titles[$type.':'.$id] ??= (function () use ($type, $id) {
            try {
                $def = $this->rs->definition($type);
                $row = $this->rs->present($def, $this->rs->find($type, $id));

                return (string) ($row['_title'] ?? $row['name'] ?? '—');
            } catch (ApiError) {
                return '—';
            }
        })();
    }

    private function label(string $f): string
    {
        return self::LABELS[$f] ?? ucfirst(str_replace('_', ' ', preg_replace('/_id$/', '', $f)));
    }

    private function human(string $v): string
    {
        return $v === '' ? '' : (self::NAMES[$v] ?? ucfirst(str_replace('_', ' ', $v)));
    }

    private function money(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        $s = Dec::round(Dec::norm($v), 2);

        return (str_starts_with($s, '-') ? '−$' : '$').number_format((float) ltrim($s, '-'), 2);
    }

    private function percent(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }

        return rtrim(rtrim(number_format((float) Dec::mul(Dec::norm($v), '100'), 3), '0'), '.').'%';
    }

    private function date(mixed $v): string
    {
        if (! $v) {
            return '—';
        }
        try {
            return Carbon::parse((string) $v)->format('M j, Y');
        } catch (\Throwable) {
            return (string) $v;
        }
    }
}
