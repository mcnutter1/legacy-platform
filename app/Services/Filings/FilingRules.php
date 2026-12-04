<?php

namespace App\Services\Filings;

use Carbon\CarbonImmutable;

/**
 * The filings a business or trust owes, by entity type, tax classification, state and activity. Each rule says when it
 * applies, how its periods and due dates work, the form, authority, fee and portal, what to have ready, and its source
 * (docs/ENTITY_FILINGS.md). Due dates are calendars to track, not tax advice; rules are "implemented", not "verified",
 * until a professional signs off on docs/ENTITY_FILINGS.md.
 */
final class FilingRules
{
    public const VERSION = '2026.12';

    private const BUSINESS = ['llc', 'corporation', 's_corp', 'c_corp', 'partnership'];

    private const CORPS = ['corporation', 's_corp', 'c_corp'];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            // ---- State entity maintenance
            ['key' => 'nj_annual_report', 'title' => 'NJ annual report', 'kind' => 'annual_report', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Revenue and Enterprise Services',
                'form' => 'Annual Report', 'when' => ['kinds' => self::BUSINESS, 'state' => 'NJ'], 'cadence' => 'annual', 'due' => ['anniversary_month_end'],
                'fee' => '75.00', 'portal' => 'https://www.njportal.com/DOR/AnnualReports', 'packet' => 'annual_report', 'adopt' => '/annual report/i',
                'checklist' => ['NJ business entity ID (10 digits)', 'Registered agent name and NJ street address', 'Main business address', 'Names and addresses of managers/members (or officers and directors)',
                    'NAICS code', 'Card or e-check for the $75 fee'],
                'note' => 'Due by the end of the month the entity was formed in, every year starting the year after formation. Two missed years revokes the entity’s standing.',
                'steps' => [
                    ['Open the NJ annual report page and enter the business entity ID', 'entity:state_entity_id', 'The 10-digit ID on the formation certificate; the portal looks the business up by it.'],
                    ['Confirm the business name', 'entity:name', null],
                    ['Registered agent', 'entity:registered_agent', 'Must have a New Jersey street address; update it here if it changed.'],
                    ['Main business address', 'entity:principal_address', null],
                    ['Members / managers', 'roles', 'List each with a business or home address.'],
                    ['NAICS code', 'entity:naics_code', 'Six digits describing the business activity.'],
                    ['Email for the confirmation', 'inbox', 'Use this address so NJ’s confirmation files itself here and marks the report filed.'],
                    ['Pay the fee', 'fee', 'Card or e-check. Keep the confirmation page open until the email arrives.'],
                ],
                'source' => 'N.J.S.A. 42:2C-36 (LLCs), 14A:4-5 (corporations); NJ DORES annual report fees'],
            ['key' => 'de_llc_tax', 'title' => 'Delaware LLC annual tax', 'kind' => 'franchise_tax', 'jurisdiction' => 'DE', 'authority' => 'Delaware Division of Corporations', 'form' => 'Annual tax',
                'when' => ['kinds' => ['llc', 'partnership'], 'state' => 'DE'], 'cadence' => 'annual', 'due' => ['fixed', 6, 1],
                'fee' => '300.00', 'portal' => 'https://corp.delaware.gov/paytaxes/', 'packet' => 'annual_report', 'adopt' => '/delaware|annual tax/i',
                'checklist' => ['Delaware file number', 'Card or ACH for the $300 tax'], 'note' => 'No report is filed; the $300 tax for the prior year is due June 1. Late payment adds a $200 penalty plus interest.',
                'steps' => [
                    ['Open the Delaware tax payment page and enter the file number', 'entity:state_entity_id', null],
                    ['Pay the annual tax', 'fee', null],
                    ['Email for the receipt', 'inbox', 'Use this address so the receipt files itself here.'],
                ],
                'source' => '6 Del. C. § 18-1107 (LLC), § 17-1109 (LP)'],
            ['key' => 'de_corp_franchise', 'title' => 'Delaware annual report and franchise tax', 'kind' => 'franchise_tax', 'jurisdiction' => 'DE', 'authority' => 'Delaware Division of Corporations',
                'form' => 'Annual Franchise Tax Report', 'when' => ['kinds' => self::CORPS, 'state' => 'DE'], 'cadence' => 'annual', 'due' => ['fixed', 3, 1],
                'fee' => '225.00', 'portal' => 'https://corp.delaware.gov/paytaxes/', 'packet' => 'annual_report', 'adopt' => '/delaware|franchise/i',
                'checklist' => ['Delaware file number', 'Officers and directors with addresses', 'Authorized shares and, for the assumed par value method, gross assets and issued shares'],
                'note' => 'Fee shown is the minimum ($175 tax + $50 report) under the authorized shares method; the assumed par value method is often far lower for many authorized shares.',
                'source' => '8 Del. C. §§ 502–503'],

            // ---- Income tax returns
            ['key' => 'fed_schedule_c', 'title' => 'Schedule C with the owner’s Form 1040', 'kind' => 'income_tax_return', 'jurisdiction' => 'US', 'authority' => 'IRS (and the owner’s state return)',
                'form' => 'Form 1040 Schedule C / SE', 'when' => ['kinds' => ['llc', 'sole_prop'], 'classifications' => ['disregarded', 'none', null], 'owners' => 'single_person'],
                'cadence' => 'annual', 'due' => ['month_after_year_end', 4, 15], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.irs.gov/filing', 'packet' => 'schedule_c', 'adopt' => '/schedule c/i',
                'checklist' => ['Business income and expenses for the year (books closed)', '1099-NEC / 1099-K forms received', 'Home office, vehicle and depreciation details',
                    'NJ residents: report the net profit on NJ-1040 (NJ-BUS-1)', 'Estimated tax payments made'],
                'note' => 'A single-member LLC taxed as a disregarded entity does not file its own income tax return; its profit goes on the owner’s Schedule C, with self-employment tax on Schedule SE.',
                'steps' => [
                    ['Enter in your tax software (or send to your CPA)', null, 'Schedule C is filed with the owner’s Form 1040, not on a state portal.'],
                    ['Business name and EIN', 'entity:name', null],
                    ['Principal business code (NAICS)', 'entity:naics_code', null],
                    ['Gross receipts (line 1)', 'figure:gross', null],
                    ['Net profit (line 31)', 'figure:net', null],
                ],
                'source' => 'Treas. Reg. § 301.7701-3; IRC § 6072(a); N.J.S.A. 54A:5-1'],
            ['key' => 'fed_1065', 'title' => 'Federal partnership return and K-1s', 'kind' => 'partnership_return', 'jurisdiction' => 'US', 'authority' => 'IRS', 'form' => 'Form 1065 + Schedules K-1',
                'when' => ['classifications' => ['partnership']], 'cadence' => 'annual', 'due' => ['month_after_year_end', 3, 15], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.irs.gov/forms-pubs/about-form-1065', 'packet' => 'entity_return', 'adopt' => '/1065/i',
                'checklist' => ['Books closed and reconciled', 'Each partner’s capital account and ownership percentage', 'Guaranteed payments and distributions by partner', 'Schedule K-1 for each partner'],
                'note' => 'An extension (Form 7004) moves the return six months. Late filing is charged per partner per month.', 'source' => 'IRC §§ 6031, 6072(b), 6698'],
            ['key' => 'nj_1065', 'title' => 'NJ partnership return', 'kind' => 'partnership_return', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Taxation', 'form' => 'NJ-1065 (+ NJ-K-1s)',
                'when' => ['classifications' => ['partnership'], 'state' => 'NJ'], 'cadence' => 'annual', 'due' => ['month_after_year_end', 4, 15], 'roll' => true,
                'fee' => 'partnership_fee', 'portal' => 'https://www.nj.gov/treasury/taxation/', 'packet' => 'entity_return', 'adopt' => '/nj-1065/i',
                'checklist' => ['Federal Form 1065 figures', 'Partners’ addresses and residency', 'Nonresident partner tax (NJ-1065E) if any partner is a nonresident'],
                'note' => 'Partnerships with more than two owners and NJ-source income pay a $150-per-owner filing fee (capped at $250,000).', 'source' => 'N.J.S.A. 54A:8-6(b)'],
            ['key' => 'fed_1120s', 'title' => 'Federal S corporation return and K-1s', 'kind' => 'income_tax_return', 'jurisdiction' => 'US', 'authority' => 'IRS', 'form' => 'Form 1120-S + Schedules K-1',
                'when' => ['classifications' => ['s_corp']], 'cadence' => 'annual', 'due' => ['month_after_year_end', 3, 15], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.irs.gov/forms-pubs/about-form-1120-s', 'packet' => 'entity_return', 'adopt' => '/1120-?s/i',
                'checklist' => ['Books closed and reconciled', 'Officer compensation (W-2) — must be reasonable', 'Shareholder basis and distributions', 'Schedule K-1 for each shareholder'],
                'note' => 'An extension (Form 7004) moves the return six months.', 'source' => 'IRC §§ 6037, 6072(b), 6699'],
            ['key' => 'nj_cbt100s', 'title' => 'NJ S corporation return', 'kind' => 'income_tax_return', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Taxation', 'form' => 'CBT-100S',
                'when' => ['classifications' => ['s_corp'], 'state' => 'NJ'], 'cadence' => 'annual', 'due' => ['month_after_year_end', 4, 15], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.nj.gov/treasury/taxation/', 'packet' => 'entity_return', 'adopt' => '/cbt-100s/i',
                'checklist' => ['Federal Form 1120-S figures', 'NJ S corporation election (CBT-2553) on file', 'NJ minimum tax, which scales with NJ gross receipts'],
                'note' => 'Due one month after the federal 1120-S. NJ requires its own S election; without it the corporation is taxed as a C corporation in NJ.', 'source' => 'N.J.S.A. 54:10A-15, 54:10A-5(e)'],
            ['key' => 'fed_1120', 'title' => 'Federal corporate income tax return', 'kind' => 'income_tax_return', 'jurisdiction' => 'US', 'authority' => 'IRS', 'form' => 'Form 1120',
                'when' => ['classifications' => ['c_corp']], 'cadence' => 'annual', 'due' => ['month_after_year_end', 4, 15], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.irs.gov/forms-pubs/about-form-1120', 'packet' => 'entity_return', 'adopt' => '/1120\b(?!-s)/i',
                'checklist' => ['Books closed and reconciled', 'Estimated tax payments', 'Depreciation and carryforwards'],
                'note' => 'An extension (Form 7004) moves the return six months, not the tax.', 'source' => 'IRC §§ 6012, 6072(a)'],
            ['key' => 'nj_cbt100', 'title' => 'NJ corporation business tax return', 'kind' => 'income_tax_return', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Taxation', 'form' => 'CBT-100',
                'when' => ['classifications' => ['c_corp'], 'state' => 'NJ'], 'cadence' => 'annual', 'due' => ['month_after_year_end', 5, 15], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.nj.gov/treasury/taxation/', 'packet' => 'entity_return', 'adopt' => '/cbt-100\b(?!s)/i',
                'checklist' => ['Federal Form 1120 figures', 'NJ minimum tax, which scales with NJ gross receipts', 'Installment payments made'],
                'note' => 'Due one month after the federal 1120.', 'source' => 'N.J.S.A. 54:10A-15'],
            ['key' => 'fed_1041', 'title' => 'Federal trust or estate income tax return', 'kind' => 'trust_return', 'jurisdiction' => 'US', 'authority' => 'IRS', 'form' => 'Form 1041 + Schedules K-1',
                'when' => ['kinds' => ['trust', 'estate'], 'classifications' => ['complex_trust', 'simple_trust', 'estate']], 'cadence' => 'annual', 'due' => ['month_after_year_end', 4, 15], 'roll' => true,
                'fee' => null, 'portal' => 'https://www.irs.gov/forms-pubs/about-form-1041', 'packet' => 'none', 'adopt' => '/1041/i',
                'checklist' => ['Trust income, deductions and distributions', 'Beneficiaries’ K-1 details', 'Fiduciary fees'],
                'note' => 'Required when gross income is $600 or more, or any beneficiary is a nonresident alien. Grantor trusts generally report on the grantor’s own return instead.',
                'source' => 'IRC §§ 6012(a)(4), 6072(a)'],
            ['key' => 'nj_1041', 'title' => 'NJ fiduciary income tax return', 'kind' => 'trust_return', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Taxation', 'form' => 'NJ-1041',
                'when' => ['kinds' => ['trust', 'estate'], 'classifications' => ['complex_trust', 'simple_trust', 'estate'], 'state' => 'NJ'], 'cadence' => 'annual', 'due' => ['month_after_year_end', 4, 15],
                'roll' => true, 'fee' => null, 'portal' => 'https://www.nj.gov/treasury/taxation/', 'packet' => 'none', 'adopt' => '/nj-1041/i',
                'checklist' => ['Federal Form 1041 figures', 'NJ-source income'], 'note' => 'Resident trusts with NJ gross income over $10,000 file.', 'source' => 'N.J.S.A. 54A:8-3.1'],

            // ---- Information and payroll returns
            ['key' => 'fed_1099_nec', 'title' => '1099-NEC for contractors', 'kind' => 'information_return', 'jurisdiction' => 'US', 'authority' => 'IRS', 'form' => 'Form 1099-NEC (+ 1096 if on paper)',
                'when' => ['kinds' => array_merge(self::BUSINESS, ['sole_prop']), 'flag' => 'pays_contractors'], 'cadence' => 'annual', 'due' => ['fixed', 1, 31], 'roll' => true,
                'fee' => null, 'portal' => 'https://www.irs.gov/filing/e-file-information-returns-with-iris', 'packet' => 'contractors', 'adopt' => '/1099/i',
                'checklist' => ['A W-9 (name, address, TIN) from every contractor', 'Total paid to each in the year, excluding card and payment-app payments (those are reported on 1099-K)',
                    'Copies to each contractor and the IRS by January 31 (IRIS e-file is free)', 'Check whether New Jersey wants a copy (it does when NJ tax was withheld)'],
                'note' => 'Required for each non-corporate contractor paid at least $600 in 2025, or $2,000 for payments made in 2026 and later.',
                'source' => 'IRC §§ 6041, 6041A, 6071(c); P.L. 119-21 § 70433 (threshold)'],
            ['key' => 'fed_941', 'title' => 'Quarterly federal payroll return', 'kind' => 'payroll_return', 'jurisdiction' => 'US', 'authority' => 'IRS', 'form' => 'Form 941',
                'when' => ['flag' => 'has_employees'], 'cadence' => 'quarterly', 'due' => ['quarter_month_end'], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.irs.gov/forms-pubs/about-form-941', 'packet' => 'payroll', 'adopt' => '/941/i',
                'checklist' => ['Wages, tips and withholding for the quarter', 'Federal tax deposits made (EFTPS)'], 'note' => 'Due the last day of the month after each quarter.', 'source' => 'Treas. Reg. § 31.6071(a)-1'],
            ['key' => 'fed_940_w2', 'title' => 'Annual payroll filings (940, W-2/W-3)', 'kind' => 'payroll_return', 'jurisdiction' => 'US', 'authority' => 'IRS / SSA', 'form' => 'Form 940; Forms W-2 and W-3',
                'when' => ['flag' => 'has_employees'], 'cadence' => 'annual', 'due' => ['fixed', 1, 31], 'roll' => true, 'fee' => null,
                'portal' => 'https://www.ssa.gov/employer/', 'packet' => 'payroll', 'adopt' => '/940|w-2/i',
                'checklist' => ['Each employee’s annual wages and withholding', 'FUTA deposits', 'W-2 copies to employees by January 31'], 'note' => 'W-2s go to employees and the SSA by January 31.',
                'source' => 'IRC § 6071(c); Treas. Reg. § 31.6071(a)-1'],
            ['key' => 'nj_927', 'title' => 'NJ quarterly payroll returns', 'kind' => 'payroll_return', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Taxation / Department of Labor',
                'form' => 'NJ-927 and WR-30', 'when' => ['flag' => 'has_employees', 'state' => 'NJ'], 'cadence' => 'quarterly', 'due' => ['quarter_month_day', 1, 30], 'roll' => true,
                'fee' => null, 'portal' => 'https://www.nj.gov/treasury/revenue/', 'packet' => 'payroll', 'adopt' => '/nj-927|wr-30/i',
                'checklist' => ['NJ gross income tax withheld', 'UI/DI/FLI contributions', 'Each employee’s wages for the WR-30'], 'note' => 'Due the 30th day of the month after each quarter.',
                'source' => 'N.J.A.C. 18:35-7.2; N.J.S.A. 43:21-14'],

            // ---- Sales tax
            ['key' => 'nj_st50', 'title' => 'NJ sales and use tax return', 'kind' => 'sales_tax', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Taxation', 'form' => 'ST-50 (quarterly)',
                'when' => ['flag' => 'collects_sales_tax', 'state' => 'NJ'], 'cadence' => 'quarterly', 'due' => ['quarter_month_day', 1, 20], 'roll' => true,
                'fee' => null, 'portal' => 'https://www.nj.gov/treasury/taxation/businesses/salesandusetax/', 'packet' => 'sales_tax', 'adopt' => '/st-50|sales (and|&) use/i',
                'checklist' => ['Gross receipts for the quarter', 'Taxable vs. exempt sales (with exemption certificates)', 'Use tax on untaxed purchases', 'Monthly ST-51 payments already made'],
                'note' => 'File even when nothing is owed. A business that only occasionally collects can ask to file annually.', 'steps' => [
                    ['Sign in to the NJ Tax Portal and open the Sales and Use Tax account', null, 'Use the business’s NJ taxpayer ID (EIN followed by 000).'],
                    ['Return period', 'period_range', null],
                    ['Gross receipts', 'figure:gross', 'From the books; includes exempt sales.'],
                    ['Taxable receipts and sales tax collected', null, 'Separate taxable from exempt sales; the books don’t record which sales were taxed.'],
                    ['Use tax on untaxed purchases', null, 'Out-of-state purchases used in NJ without sales tax.'],
                    ['Confirmation email', 'inbox', 'Set it on the portal profile so receipts file themselves here.'],
                ],
                'source' => 'N.J.S.A. 54:32B-17; N.J.A.C. 18:24-11'],
            ['key' => 'nj_st51', 'title' => 'NJ monthly sales tax payment', 'kind' => 'sales_tax', 'jurisdiction' => 'NJ', 'authority' => 'NJ Division of Taxation', 'form' => 'ST-51',
                'when' => ['flag' => 'collects_sales_tax', 'state' => 'NJ', 'sales_tax_frequency' => 'monthly'], 'cadence' => 'monthly_non_quarter', 'due' => ['month_day', 1, 20], 'roll' => true,
                'fee' => null, 'portal' => 'https://www.nj.gov/treasury/taxation/businesses/salesandusetax/', 'packet' => 'sales_tax', 'adopt' => '/st-51/i',
                'checklist' => ['Tax collected in the month'], 'note' => 'Required in the first two months of a quarter when the prior year’s tax was over $30,000.', 'steps' => [
                    ['Sign in to the NJ Tax Portal and open the Sales and Use Tax account', null, null],
                    ['Month', 'period_range', null],
                    ['Sales tax collected in the month', null, 'From your point-of-sale or invoices.'],
                    ['Confirmation email', 'inbox', null],
                ],
                'source' => 'N.J.S.A. 54:32B-17(b)'],
        ];
    }

    public static function get(string $key): ?array
    {
        foreach (self::all() as $r) {
            if ($r['key'] === $key) {
                return $r;
            }
        }

        return null;
    }

    /** States the entity is formed or registered in. */
    public static function states(object $e): array
    {
        $foreign = json_decode((string) ($e->foreign_states ?? ''), true) ?: [];

        return array_values(array_unique(array_filter(array_map(fn ($s) => strtoupper(trim((string) $s)), array_merge([$e->jurisdiction], (array) $foreign)))));
    }

    /**
     * Does the rule apply to this entity? Returns [bool, reason].
     *
     * @param  list<object>  $owners  ownership rows {owner_type, fraction}
     */
    public static function applies(array $rule, object $e, array $owners): array
    {
        $w = $rule['when'];
        if (isset($w['kinds']) && ! in_array($e->kind, $w['kinds'], true)) {
            return [false, 'Not a '.implode(' / ', array_map(fn ($k) => str_replace('_', ' ', $k), $w['kinds']))];
        }
        if (array_key_exists('classifications', $w) && ! in_array($e->tax_classification, $w['classifications'], true)) {
            return [false, 'Taxed as '.str_replace('_', ' ', (string) ($e->tax_classification ?: 'unset'))];
        }
        if (isset($w['state']) && ! in_array($w['state'], self::states($e), true)) {
            return [false, "Not formed or registered in {$w['state']}"];
        }
        if (isset($w['flag']) && ! $e->{$w['flag']}) {
            return [false, match ($w['flag']) {
                'has_employees' => 'No employees', 'pays_contractors' => 'Doesn’t pay contractors', default => 'Doesn’t collect sales tax'
            }];
        }
        if (isset($w['sales_tax_frequency']) && $e->sales_tax_frequency !== $w['sales_tax_frequency']) {
            return [false, 'Files sales tax '.($e->sales_tax_frequency ?: 'quarterly')];
        }
        if (($w['owners'] ?? null) === 'single_person' && (count($owners) > 1 || (($owners[0]->owner_type ?? 'person') !== 'person'))) {
            return [false, 'More than one owner, or owned by an entity'];
        }
        $where = isset($w['state']) ? " in {$w['state']}" : '';

        return [true, match (true) {
            isset($w['flag']) => match ($w['flag']) {
                'has_employees' => 'Has employees', 'pays_contractors' => 'Pays contractors', default => 'Collects sales tax'
            }.$where,
            ($w['owners'] ?? null) === 'single_person' => 'Single-owner '.strtoupper((string) $e->kind).' taxed as a disregarded entity',
            isset($w['classifications']) => 'Taxed as '.str_replace('_', ' ', (string) $e->tax_classification).$where,
            default => ucfirst(str_replace('_', ' ', $e->kind === 'llc' ? 'LLC' : (string) $e->kind)).$where,
        }];
    }

    /**
     * Periods of a rule near today: [label, start, end, due]. Annual ones from 60 days past to ~15 months ahead;
     * quarterly and monthly from 30 days past to 120 days ahead. Never before formation or after dissolution.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function periods(array $rule, object $e, CarbonImmutable $today): array
    {
        $formed = $e->formed_on ? CarbonImmutable::parse($e->formed_on) : null;
        $ended = $e->dissolved_on ? CarbonImmutable::parse($e->dissolved_on) : null;
        [$fm, $fd] = array_map('intval', explode('-', preg_match('/^\d{2}-\d{2}$/', (string) $e->fiscal_year_end) ? $e->fiscal_year_end : '12-31'));
        $roll = fn (CarbonImmutable $d) => ($rule['roll'] ?? false) ? self::businessDay($d) : $d;
        $out = [];
        if ($rule['cadence'] === 'annual') {
            for ($y = $today->year - 2; $y <= $today->year + 1; $y++) {
                if ($rule['due'][0] === 'anniversary_month_end') {
                    if (! $formed || $y <= $formed->year) {
                        continue;
                    }
                    [$label, $start, $end] = [(string) $y, "{$y}-01-01", "{$y}-12-31"];
                    $due = CarbonImmutable::create($y, $formed->month, 1)->endOfMonth()->startOfDay();
                } else {
                    $endD = CarbonImmutable::create($y, $fm, 1)->setDay(min($fd, CarbonImmutable::create($y, $fm, 1)->daysInMonth));
                    if ($formed && $endD->lt($formed)) {
                        continue;
                    }
                    $label = $fm === 12 && $fd === 31 ? (string) $y : 'FY '.$endD->toDateString();
                    [$start, $end] = [$endD->subYear()->addDay()->toDateString(), $endD->toDateString()];
                    $due = match ($rule['due'][0]) {
                        'fixed' => CarbonImmutable::create($endD->year + 1, $rule['due'][1], $rule['due'][2]),
                        default => $endD->startOfMonth()->addMonths($rule['due'][1])->setDay($rule['due'][2]),
                    };
                }
                if ($ended && CarbonImmutable::parse($start)->gt($ended)) {
                    continue;
                }
                $due = $roll($due);
                if ($due->lt($today->subDays(60)) || $due->gt($today->addDays(460))) {
                    continue;
                }
                $out[] = [$label, $start, $end, $due->toDateString()];
            }

            return $out;
        }
        $months = $rule['cadence'] === 'quarterly' ? 3 : 1;
        $cursor = $today->subMonths(5)->startOfMonth();
        $cursor = $months === 3 ? $cursor->firstOfQuarter() : $cursor;
        for ($i = 0; $i < 12; $i++, $cursor = $cursor->addMonths($months)) {
            $start = $cursor;
            $end = $cursor->addMonths($months)->subDay();
            if ($rule['cadence'] === 'monthly_non_quarter' && $end->month % 3 === 0) {
                continue;
            }
            if (($formed && $end->lt($formed)) || ($ended && $start->gt($ended))) {
                continue;
            }
            $after = $end->addDay();
            $due = $roll($rule['due'][0] === 'quarter_month_end' ? $after->endOfMonth()->startOfDay() : $after->setDay(min($rule['due'][2], $after->daysInMonth)));
            if ($due->lt($today->subDays(30)) || $due->gt($today->addDays(120))) {
                continue;
            }
            $out[] = [$months === 3 ? $end->year.'-Q'.$end->quarter : $end->format('Y-m'), $start->toDateString(), $end->toDateString(), $due->toDateString()];
        }

        return $out;
    }

    /** Weekends and federal legal holidays push a tax deadline to the next business day (IRC § 7503; NJ follows). */
    public static function businessDay(CarbonImmutable $d): CarbonImmutable
    {
        while ($d->isWeekend() || self::holiday($d)) {
            $d = $d->addDay();
        }

        return $d;
    }

    public static function holiday(CarbonImmutable $d): bool
    {
        $y = $d->year;
        $nth = fn (int $m, int $n) => CarbonImmutable::create($y, $m, 1)->nthOfMonth($n, CarbonImmutable::MONDAY);
        $observed = function (int $m, int $day) use ($y) {
            $h = CarbonImmutable::create($y, $m, $day);

            return $h->isSaturday() ? $h->subDay() : ($h->isSunday() ? $h->addDay() : $h);
        };
        $days = [$observed(1, 1), $nth(1, 3), $nth(2, 3), CarbonImmutable::create($y, 5, 1)->lastOfMonth(CarbonImmutable::MONDAY), $observed(6, 19), $observed(7, 4),
            $nth(9, 1), $nth(10, 2), $observed(11, 11), CarbonImmutable::create($y, 11, 1)->nthOfMonth(4, CarbonImmutable::THURSDAY), $observed(12, 25),
            // DC Emancipation Day closes the IRS and moves April deadlines.
            $observed(4, 16)];
        foreach ($days as $h) {
            if ($h && $h->isSameDay($d)) {
                return true;
            }
        }

        return false;
    }
}
