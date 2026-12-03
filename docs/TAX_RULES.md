# Tax rule source register

Every value in `runners/legacy_runners/tax/packs/*.json` must trace to an authority below. A pack is **draft** until a
named professional approves its exact content hash in *Tax → Rule packs*; runs using any draft or provisional pack are
labeled **estimate**. Editing a pack changes its hash and requires re-approval.

| Pack | Status | Primary authority |
| --- | --- | --- |
| `us-2025` v2025.1 | enacted · draft until approved | Rev. Proc. 2024-40; Pub. L. 119-21 (OBBBA) amendments for 2025; 2025 Form 1040 & instructions |
| `us-2026` v2026.1 | enacted · draft | Rev. Proc. 2025-32; Pub. L. 119-21 provisions effective 2026. Verify against final 2026 forms |
| `nj-2025` v2025.1 | enacted · draft | N.J.S.A. 54A; 2025 NJ-1040 instructions (full-year residents) |
| `nj-2026` v2026.1 | **provisional** | Carries 2025 structure (NJ brackets are not indexed) until 2026 NJ-1040 instructions publish |

## Federal rule keys → authority

| Key | What it parameterizes | Authority |
| --- | --- | --- |
| `std_deduction`, `additional_std` | Standard / age-blind additional deduction | IRC §63(c); Rev. Proc. §3.15–3.16; OBBBA §70102 |
| `brackets` | Ordinary rate schedules by filing status | IRC §1(j); Rev. Proc. §3.01 |
| `cg_thresholds`, `unrecaptured_1250_rate`, `collectibles_rate` | Qualified dividend / LTCG 0-15-20% breakpoints; 25% and 28% rates | IRC §1(h); Rev. Proc. §3.03; Sch. D worksheet |
| `niit` | 3.8% NIIT thresholds (not indexed) | IRC §1411; Form 8960 |
| `addl_medicare`, `payroll` | 0.9% Additional Medicare; SS wage base; SE tax factors | IRC §3101(b)(2), §1401; SSA wage base announcement; Form 8959, Sch. SE |
| `amt` | Exemption, phase-out, 26/28% breakpoint | IRC §55; Rev. Proc. §3.11; OBBBA §70107; Form 6251 |
| `ctc` | Child tax credit, refundable portion, phase-out | IRC §24; OBBBA §70104; Sch. 8812 |
| `salt` | SALT cap and MAGI phase-down | IRC §164(b)(7) as amended by OBBBA §70120 |
| `senior_deduction` | $6,000 age-65 deduction 2025–2028 + phase-out | OBBBA §70103 |
| `tips_deduction`, `overtime_deduction` | Qualified tips / overtime deductions 2025–2028 | OBBBA §70201, §70202 |
| `car_loan_interest` | Qualified passenger vehicle loan interest | OBBBA §70203 |
| `qbi` | §199A thresholds and phase-in range | IRC §199A; Rev. Proc. §3.27; OBBBA §70105; Form 8995/8995-A |
| `itemized` | Mortgage limit, medical floor, charitable floors/caps (2026+) | IRC §163(h), §213, §170; OBBBA §70111, §70425 |
| Deduction election | Every run computes the full return twice (standard and itemized, including SALT phase-down, IRC 68 2/37 limit, AMT and NJ) and uses the lower combined federal + NJ tax unless the unit elects one (`itemized.election` tax input: auto/standard/itemized, IRC 63(e)); a costly election is flagged with its cost | IRC §63(b), (d), (e) |
| `capital_loss_limit` | $3,000/$1,500 ordinary offset | IRC §1211(b) |
| `passive_allowance` | $25,000 rental allowance and MAGI phase-out | IRC §469(i) |
| `ss_taxability` | Base amounts for taxable Social Security | IRC §86; Pub. 915 worksheet |
| `estimated_tax` | Safe harbor 90%/100%/110% and AGI threshold | IRC §6654(d); Form 2210 |
| `contribution_limits` | 401(k)/403(b), catch-up incl. ages 60–63, IRA, HSA | IRC §402(g), §414(v), §219, §223; Notice 2024-80 / 2025 notice |
| `section_179` | Dollar limit and phase-out | IRC §179(b); OBBBA §70306 |
| `estate_gift` | Basic exclusion, annual exclusion | IRC §2010(c), §2503(b); OBBBA §70106 |

## New Jersey rule keys → authority

| Key | Authority |
| --- | --- |
| `brackets` | N.J.S.A. 54A:2-1; NJ-1040 Tax Rate Schedules A/B |
| `filing_threshold` | N.J.S.A. 54A:2-4; NJ-1040 instructions "Who must file" |
| `exemptions` | N.J.S.A. 54A:3-1 (personal, 65+, blind/disabled, dependents, college student dependents, veterans) |
| `medical_floor` | N.J.S.A. 54A:3-3 (2% of NJ gross income) |
| `property_tax` | N.J.S.A. 54A:3A-17 (deduction up to $15,000 or $50 credit; renters 18% of rent) |
| `pension_exclusion` | N.J.S.A. 54A:6-10 / 6-15 (income limits; full-year residents 62+) |
| `nj_child_credit` | N.J.S.A. 54A:4-17.1 (child under 6, income bands) |
| `nj_529_deduction` | N.J.S.A. 54A:3-10 (NJBEST contributions up to $10,000 with income limit) |
| `estimated_tax` | N.J.S.A. 54A:9-6; NJ-1040-ES (80% / 100% safe harbor) |
| `inheritance` | N.J.S.A. 54:34 (Class A exempt; Class C/D rates) — used by the estate model |

## Estate outlook (planning estimate, `resources/js/lib/estate.ts`)

Floats, from Forecasting balances; not the estate runner. Federal estate tax: IRC §2001(c) rate table and the
§2010(c) basic exclusion of $15M for 2026 (Pub. L. 119-21), indexed with the forecast's inflation; the first spouse's
unused exclusion is added when portability is assumed (§2010(c)(4), requires a timely Form 706). Life insurance owned
by the insured is included (§2042); trust-owned (ILIT) is excluded. 529 balances are excluded (§529(c)(4)). New
Jersey: no estate tax since 2018 (N.J.S.A. 54:38-1); inheritance tax not applied because heirs are children (Class A).
Heirs' income tax on inherited pre-tax accounts uses a flat assumed rate (default 30%) under the 10-year rule
(§401(a)(9)(H)). Step-up in basis (§1014) shown for property with a recorded basis. Implemented; fixtures in
`resources/js/test/estate.test.ts`; not verified against a filed return.

## Property tax records (inputs, not engine rules)

| Item | Source |
| --- | --- |
| Assessed land/improvements/total, property class, prior-year levy (`LAST_YR_TX`), deed book/page/date, sale price | NJ MOD-IV tax list via NJOGIS statewide parcels (public ArcGIS service); refreshed on lookup |
| Quarterly due dates Feb 1 / May 1 / Aug 1 / Nov 1, 10-day grace | N.J.S.A. 54:4-66, 54:4-67 |
| Projected installments = prior-year levy ÷ 4 (status `projected`, source `estimate`) | NJ preliminary bills are half the prior year (N.J.S.A. 54:4-66); final bills differ — replace with bill amounts |
| Billed amounts, balances, interest due and payments (source `tax_portal`) | Municipal Edmunds GovTech WIPP tax account (public), read daily when a property links its "View taxes" page |

Portal payments carry no quarter: each is matched to a consecutive run of paid quarters whose total it covers (up
to 25% over, the excess being late interest). The expense is dated when the payment posted — a cash-basis taxpayer
deducts real-estate tax in the year paid (Treas. Reg. §1.164-1(a)), so a late Q4 paid in January lands in the next
year. Delinquent interest (N.J.S.A. 54:5-32) is personal interest and is **not** added to the deductible tax. Quarters
older than the portal's payment history use the due date as the paid date.

Only **paid** installments become `property_expenses` (category `property_tax`), which is what the engine reads for
Schedule A real-estate tax, the NJ property-tax deduction/credit and Schedule E. For a closed year, projections never
reach a return. For the current year (a forecast), installments not yet paid are added, and a property with neither
bills nor installments uses its public-record annual tax; each such estimate is listed in the run's assumptions.

## Current-year forecast inputs (estimates, labeled as assumptions)

| Item | Treatment |
| --- | --- |
| Wages without a W-2 | Latest approved paycheck per employer: YTD + remaining regular paychecks (pay frequency) × the current amounts, with current bonus/RSU pay excluded from the repeat. Without YTD taxable-wage lines, box 1 = gross − cafeteria-plan deductions (medical, dental, vision, HSA, FSA) − 401(k); boxes 3/5 = gross − cafeteria-plan deductions (IRC 125, 3121(a)(5)(C)). Box 6 = Medicare + Additional Medicare. |
| Mortgage interest | An approved Form 1098 linked to the debt is the year's actual. Otherwise year to date = the debt's statement "interest paid this year" (plus payments recorded after its date), else recorded payments. When the debt has a balance, rate and monthly payment (or term), the rest of the year — or the whole year with nothing recorded, including a closed year without a 1098 — comes from the amortization schedule (`DebtSchedule`): history rebuilt backward from the current balance, using each recorded payment's principal/interest split where one exists (matched to the nearest due date) and assuming the scheduled payment otherwise, starting at the first payment date when set; interest = balance × rate ÷ 12 per payment, rounded to cents, P&I = payment less escrow. Without a payment: balance × rate, or the year-to-date pace without a rate; neither → missing-input note. Loans secured by a rental/second home go to Schedule E with that property only. Principal outstanding defaults to the sum of qualified-residence balances (IRC 163(h)(3)(F) limit). |
| Loan rate from an aggregator | Filled on the linked debt only when blank; values above 1 are treated as percentages. |
| Medical, cash charity, NJ 529 | Sum of included deductible items for the year (aggregator categories mapped to a deduction type, minus items the user excluded); an entered tax input wins. Medical is still subject to the 7.5%-of-AGI floor (IRC 213(a)); charity to the 60%-of-AGI cash limit (IRC 170(b)(1)(G)) and substantiation for gifts of $250+ (IRC 170(f)(8)). |
| Donated goods (Tax › Deductions) | Each donation lists items with condition, quantity and value each; value = fair market value, i.e. what a willing buyer pays for the item as is (thrift-store price). The built-in guide gives typical thrift-store ranges (Good = low, Very good = midpoint, Like new = high) as editable planning estimates, not IRS values. Worn or damaged clothing/household items count at $0 unless a single item is over $500 with a qualified appraisal. The year's total feeds `itemized.charitable_noncash` unless a tax input is entered. Checks: a gift of $250+ needs a contemporaneous written acknowledgment; non-cash gifts over $500 for the year need Form 8283 Section A with how/when acquired and cost; similar items over $5,000 need a qualified appraisal and Section B. *Implemented; not CPA-verified.* | IRC 170(f)(8), (f)(11), (f)(16); Treas. Reg. 1.170A-1(c)(2), 1.170A-13; Pub. 526, Pub. 561, Form 8283 instructions |
| Vehicle registration | Included "vehicle registration" items (user-adjusted amounts) feed `itemized.personal_property_tax`, inside the SALT cap. Only the ad valorem part of a registration fee is a personal property tax (IRC 164(b)(1); Treas. Reg. §1.164-3(c)); NJ MVC fees are weight/age-based, so NJ items need the amount set to the value-based portion (usually $0) or exclusion. |
| Dividends, interest, other income (no 1099 yet) | Aggregator transactions categorized as dividends / interest / miscellaneous income (or typed dividend/interest by Snowball) in **taxable** accounts only — accounts with tax bucket pretax/roth/hsa/education/tax_exempt or a retirement/HSA/529 kind are excluded (income inside them is not taxed when received, IRC 408(e), 223(e), 529(a)). Used only when no approved 1099-DIV / 1099-INT exists for the year. Current year: received to date plus last year's amounts for the remaining months. Qualified share: the workspace setting, else last year's 1099-DIV box 1b ÷ 1a, else 0% (all ordinary). Card rewards, refunds and reimbursements are not income. Monarch's categorized income is read for every linked account even when another connection owns the ledger; a payout seen through two connections (same account, date, amount) is kept once. Where Snowball's monthly dividends for a taxable account exceed the dividend transactions on file, one summary item per month covers the gap and is retired when transactions catch up. |

## Business and rental inputs from connected systems (inputs, not engine rules)

| Item | Treatment | Authority |
| --- | --- | --- |
| Side-business books (McNutt Finance `cash-events`) | When an entity has synced cash events for the year, they replace entity-tagged bank transactions as the Schedule C source for that year (no double count). Income accounts → line 1; contra-income → line 2; `cogs` subtype → line 4; expense accounts → the mapped line (auto-suggested from the account name, editable per connection) | IRC 61, 162; Schedule C instructions; cash method IRC 446(c)(1) |
| Business meals | Mapped meals accounts are deducted at 50% | IRC 274(n)(1) |
| Owner draws, distributions, income-tax payments | Mapped to `exclude`; never deducted | IRC 275(a)(1); draws are not expenses |
| Entity eligibility | Only `sole_prop` and `llc` with `tax_classification = disregarded` reach Schedule C, and only with a person owner in the tax unit. S-corps and partnerships report through a K-1; connected books for them raise a missing-input note | Treas. Reg. 301.7701-3 |
| Finance `reports/tax-estimate` | Stored as provisional comparison only; never an input. Its filing type (`smllc`, `scorp`, …) fills an LLC's blank `tax_classification` (audited; never overwrites) | — |
| Rental stays (Beach House PMS `stays`) | Days are counted per night (`RentalUse`). Rental days: guests at fair rent, and family paying fair rent for their main home (`family_main_home`). Personal days: owner/family use including family paying fair rent for a vacation (`family_fair_rent`), donated stays, and anyone paying less than fair rent (`below_fair_rent`); rent from those stays is still income. Owner repair days (`owner_maintenance`) and blocked/available-but-unrented days are neither. A night claimed by two stays (or a stay and a personal use-log day) counts once, personal first. Rents = gross rent + cleaning fee + kept damage deposit − refunds; platform fees are expenses. Lodging taxes collected and remitted are excluded. *Implemented and tested; not CPA-verified.* | IRC 280A(d)(2)–(3), Treas. Reg. 1.280A-1(e) (prop.); kept deposits are rent (Pub. 527) |
| Rental expense allocation and limits (runner `rental.py`) | Use ratio = rental days ÷ (rental + personal days); days offered but not rented are ignored. Rental-only costs (platform fees, management/agency fees, advertising, turnover cleaning) are not allocated. Not used as a home (personal days ≤ greater of 14 or 10% of rental days): every other expense and depreciation × use ratio, losses allowed subject to §469. Used as a home and rented 15+ days: Pub. 527 Worksheet 5-1 order — (1) rental share of mortgage interest, property tax and casualty losses plus rental-only costs; (2) rental share of operating expenses (+ prior operating carryover) limited to rent left; (3) rental share of depreciation (+ prior depreciation carryover) limited to rent left; excess of (2) and (3) carries forward separately. Personal share of interest (only when used as a home) and taxes → Schedule A. Bolton election (per property): interest and taxes × rental days ÷ days in the year (365/366); both methods are reported. Rented under 15 days and used as a home: rent excluded, no rental deductions. Carryovers come from `tax_carryforwards` kinds `rental_280a_operating` / `rental_280a_depreciation` with the property as activity. *Implemented with golden tests; not CPA-verified.* | IRC 280A(c)(5), (e), (g); Prop. Reg. 1.280A-3(c)–(d); Pub. 527 ch. 5 & Worksheet 5-1; Bolton v. Comm'r, 77 T.C. 104 (1981), aff'd 694 F.2d 556 (9th Cir. 1982); IRC 163(h)(4)(A) |
| Participation (property elections) | Active participation (for the $25,000 allowance) is assumed unless set to No on the property; material participation is the property setting, else more than 500 logged hours (Reg. 1.469-5T(a)(1)); other tests need facts about others' hours and are not assumed. | IRC 469(i); Reg. 1.469-5T |
| Rental expenses (PMS `expenses`) | `expense` → Schedule E by category; `undetermined` (improvements, mortgage payments) blocks a clean run until classified as repair or improvement | Treas. Reg. 1.263(a)-3 |
| Rental depreciation (property › Depreciation) | Building basis = entered `building_value` (price + closing costs − land; suggested split uses the assessment's improvement ratio), limited to FMV at conversion for a converted residence; straight line mid-month over 27.5 years (residential) or 39 (nonresidential — STRs with ≤7-day average stays generally fall here; follow the filed return). Components in `property_improvements`: SL-MM / SL, or MACRS GDS half-year 200DB (3/5/7/10-yr) / 150DB (15/20-yr) per Pub. 946 Table A-1; bonus % and §179 taken in the placed-in-service year off the top; disposal stops later years (half-year in the disposal year for MACRS, mid-month for SL). `fixed` carries a prior return's annual amount unchanged (labelled as an assumption) until the asset detail is entered. Total → Schedule E line 18 / Form 4562. *Implemented, not CPA-verified.* | IRC 167, 168(b)–(c), 168(k), 179, 280F; Pub. 946 Tables A-1, A-6, A-7a; Pub. 527 ch. 2 |

## Retirement planning: Social Security and projection rules (planning estimates, not engine tax rules)

| Item | Treatment | Authority / source |
| --- | --- | --- |
| PIA from earnings | Earnings capped at each year's taxable maximum, wage-indexed to the year of turning 60 (AWI series through 2025 = 72,800.33); highest 35 years / 420 = AIME (floored); 90/32/15% bend-point formula for the eligibility year (2027: $1,340 / $8,077), rounded down to the dime; COLAs from the eligibility year (through Dec 2026, 3.6%). Future earnings and wage levels are held at today's values (SSA statement convention), so results are today's dollars. Jan 1 birthdays count as the prior year. 40 credits required (quarter of coverage = 250 × AWI(y−2)/AWI(1976), rounded to $10). *Implemented and verified against a hand calculation; not reconciled to an SSA statement.* | 42 U.S.C. 413, 415; POMS RS 00605; ssa.gov/oact/cola/AWI.html, bendpoints.html, cbb.html, colaseries.html |
| Claiming | 5/9% per month for the first 36 months before FRA, 5/12% beyond; 2/3% per month delayed credits to 70; FRA 66–67 by birth year | 20 CFR 404.410, 404.313; ssa.gov/oact/ProgData/nra.html |
| Spousal | (50% of the worker's PIA − own PIA), reduced 25/36% per month (36) and 5/12% beyond for early claims; no delayed credits; only once the worker has filed | 20 CFR 404.330, 404.410; POMS RS 00615.020 |
| Survivor | 71.5% at 60 rising to 100% at survivor FRA; inherits the deceased's delayed credits; if the deceased claimed early, limited to the larger of their benefit or 82.5% of PIA (RIB-LIM); starts at the later of the death, 60, and the survivor's own claim age (capped at survivor FRA) | 20 CFR 404.338, 404.410; POMS RS 00615.320 |
| Earnings test | Before the FRA year $1 withheld per $2 above $24,480 (2026) / $25,560 (2027); in the FRA year $1 per $3 above $65,160 / $67,920; later years indexed by the plan's inflation. The recredit at FRA is ignored (conservative) | 42 U.S.C. 403(b), (f); ssa.gov/oact/cola/rtea.html |
| Horizon | Projections run through the year each participant reaches their planning age (inclusive), up to 80 years | — |
| Spending | Today's-dollar amounts grow with inflation; retirement phases (default 100% at retirement, 90% from 75, 80% from 85) and survivor share apply; pre-65 healthcare starts at retirement, Medicare-age healthcare from 65, both per person and growing at the healthcare rate | Planning assumptions (labelled on the page) |
| Debts and homes | Each active debt amortizes on its principal & interest only: an entered payment that includes escrow has the escrow removed. Escrow (taxes, insurance) becomes the linked property's annual carrying cost (unless one is set on the scenario), growing with inflation and continuing after payoff | Debt records (`payment_amount`, `escrow_amount`, collateral) |
| Burn rate | Complete months of ledger spending plus synced transactions awaiting import; transfers, card payments, trades, savings and mortgage/loan payments excluded (debts are modeled from their terms); refunds net against spending | — |

## Explicitly unsupported (runs return `unsupported`, never a guess)

Part-year / nonresident NJ (NJ-1040NR), multi-state credit beyond NJ resident credit inputs, foreign earned income
exclusion, Form 8615 kiddie tax, farm income, ISO AMT credit carryforward beyond recorded amounts, NOL computation,
§1031 exchanges, installment sales, trust/estate fiduciary returns (1041), and any form not listed in the line map.

## Approval checklist (record in the approval note)

1. Diff pack JSON against the cited authority; check every amount for each filing status.
2. `cd runners && .venv/bin/python -m pytest tests/test_tax.py -q` passes; hand-computed fixtures reviewed.
3. Run the CPA parity fixtures for the year (Tax → unit → Calculate) and reconcile key lines to a prepared return.
4. Approve in the UI with your name/credential; the hash and note are audited.
