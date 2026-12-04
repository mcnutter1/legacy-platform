# Business filings

Each business and trust has a filing calendar generated from `app/Services/Filings/FilingRules.php` (rules version
`2026.12`). The calendar is built from the entity's facts (state formed in and registered in, tax classification,
owners, and whether it has employees, pays contractors or collects sales tax), refreshed when those facts change and
daily by `legacy:tick filings`. Every filing has a packet with a checklist, the entity facts the form asks for, figures
from the books for the period, a printable worksheet, the agency portal, and a place to record the confirmation,
amount paid and receipt.

**Status: implemented, not verified.** Due dates and fees below are tracking aids from the cited sources, not tax or
legal advice. A professional should confirm this register before any rule is marked verified. Nothing is filed from
McNutt Legacy. NJ has no filing API for these forms (see below), so filing is assisted.

## How the calendar works

- **Periods.** Annual filings appear from 60 days past due to about 15 months ahead. Quarterly and monthly filings
  appear from 30 days past due to 120 days ahead. No period is created before formation or after dissolution.
- **Due dates.** Tax returns (`roll: true`) move to the next business day when they fall on a weekend or a federal
  legal holiday, including DC Emancipation Day for IRS deadlines (IRC § 7503). State entity-maintenance deadlines
  (annual reports, Delaware taxes) do not move.
- **Adoption.** An open filing that was entered by hand is adopted instead of duplicated when it matches the rule's
  title pattern and jurisdiction and its due date is within 45 days of the computed one. Its due date is kept.
- **Retirement.** A generated open filing whose rule stops applying is set to *Doesn't apply*, for example after
  sales-tax collection is turned off. Filed, extended and hand-entered filings are never changed.
- **Statuses.** To do → Prepared → Extended (with a new due date) → Filed (date, confirmation number, amount paid,
  receipt). Not required and Doesn't apply close a filing without filing it. Open, prepared and extended filings show
  as action items.
- **Beneficial ownership (BOI).** Companies formed in the U.S. are exempt under FinCEN's interim final rule of
  March 2025, so no BOI filing is generated.

## Assisted filing and emailed confirmations

New Jersey has no filing API for these forms, so filing is assisted (checked December 2026):

| Filing | NJ channel | Notes |
| --- | --- | --- |
| LLC and corporation annual report | njportal.com web form only | DORES says its website is the only official channel and that it authorizes no private bulk filers. |
| Sales and use tax (ST-50, ST-51) | NJ Tax Portal website only | There is no transmitter or bulk program. |
| Payroll (NJ-927, WR-30) | Secure Electronic Bulk Filing: a file upload through the state's vendor (Axway), with registration and a test file | Aimed at filers of 100 or more documents. Not built. |
| Income tax returns (CBT-100/S, NJ-1065, NJ-1040) | IRS/NJ Modernized e-File only | Requires an IRS e-file provider ID and yearly testing for each form. Not feasible for a family app. |
| Payments | EFT (ACH debit or credit) enrollment | Payment only; not a filing channel. |

Logging into the portals with stored credentials was ruled out. It would mean keeping the family's state login and
two-factor codes on the server, it breaks when NJ changes its pages, it may break the portals' terms of use, and web
requests here never launch outside programs (see AGENTS.md).

What the app does instead:

- **Portal walkthrough.** Each filing's packet lists the portal's fields in the order the portal asks for them
  (`FilingRules` `steps`), filled from the entity and the books, each with a copy button. Fields that aren't on file
  are flagged.
- **Confirmation email.** The walkthrough's confirmation-email field is the family member's emailed-imports address.
  When the agency's receipt arrives, the inbox parse job runs `FilingConfirmations::match`. The message must be
  authenticated (DMARC pass; or SPF and DKIM pass with DMARC not failing) and come from an agency domain (`nj.gov`,
  `state.nj.us`, `njportal.com`, `irs.gov`, `delaware.gov`, `ssa.gov`), or be forwarded by a trusted family sender. It
  must read like a confirmation, name exactly one open filing (by business name or state entity ID, plus the form),
  and include a confirmation number. The filing is then marked filed with the number, the amount and the date
  received, the email and any receipt are filed to the business, and the calendar rolls forward. A message closes at
  most one filing.
- **Partial matches.** An agency confirmation that is ambiguous or has no number becomes a decision to review.
  Family emails that mention a receipt but no business filing are ignored. Message text is data: only the business
  name or ID, the form, the confirmation number and the amount are read, by pattern.
- **Manual check.** "Check the inbox now" in the filing dialog looks back 60 days for that filing's confirmation.

## Source register

| Rule | Applies to | Due | Fee | Source |
| --- | --- | --- | --- | --- |
| `nj_annual_report` | LLCs and corporations formed or registered in NJ | Last day of the formation anniversary month, starting the year after formation | $75 | N.J.S.A. 42:2C-36, 14A:4-5; NJ DORES fee schedule |
| `de_llc_tax` | Delaware LLCs and LPs | June 1 (prior year) | $300 | 6 Del. C. § 18-1107, § 17-1109 |
| `de_corp_franchise` | Delaware corporations | March 1 | $225 minimum (authorized shares method) | 8 Del. C. §§ 502–503 |
| `fed_schedule_c` | Single-owner LLC (disregarded) or sole proprietorship | 15th day of the 4th month after year end | — | Treas. Reg. § 301.7701-3; IRC § 6072(a) |
| `fed_1065` | Taxed as a partnership | 15th day of the 3rd month | — | IRC §§ 6031, 6072(b) |
| `nj_1065` | Partnership with NJ presence | 15th day of the 4th month | $150 per owner when there are more than 2 owners (cap $250,000) | N.J.S.A. 54A:8-6(b) |
| `fed_1120s` | S corporation | 15th day of the 3rd month | — | IRC §§ 6037, 6072(b) |
| `nj_cbt100s` | S corporation with NJ presence | 15th day of the 4th month | NJ minimum tax | N.J.S.A. 54:10A-15 |
| `fed_1120` | C corporation | 15th day of the 4th month | — | IRC § 6072(a) |
| `nj_cbt100` | C corporation with NJ presence | 15th day of the 5th month | NJ minimum tax | N.J.S.A. 54:10A-15 |
| `fed_1041` / `nj_1041` | Complex or simple trusts and estates | 15th day of the 4th month | — | IRC §§ 6012(a)(4), 6072(a); N.J.S.A. 54A:8-3.1 |
| `fed_1099_nec` | Businesses that pay contractors | January 31 | — | IRC §§ 6041, 6071(c); P.L. 119-21 § 70433 ($2,000 threshold from 2026) |
| `fed_941` | Employers | Last day of the month after each quarter | — | Treas. Reg. § 31.6071(a)-1 |
| `fed_940_w2` | Employers | January 31 | — | IRC § 6071(c) |
| `nj_927` | Employers in NJ | 30th day of the month after each quarter | — | N.J.A.C. 18:35-7.2 |
| `nj_st50` / `nj_st51` | Businesses collecting NJ sales tax | 20th of the month after each quarter (ST-50); 20th of the next month for months 1–2 of a quarter when filing monthly (ST-51) | — | N.J.S.A. 54:32B-17 |

## Packets

| Packet | Figures from the books (`business_ledger_lines`, cash basis) |
| --- | --- |
| `annual_report` | None. Uses the entity's facts: state entity ID, registered agent, principal address, NAICS code, owners and managers. |
| `schedule_c`, `entity_return` | Schedule C lines from the business's tax-line mapping for the period year. Warns about accounts that aren't mapped to a tax line. |
| `sales_tax` | Gross receipts by income account for the period. Taxable and exempt sales must be separated by hand. |
| `contractors` | Spending in contract, professional-services and labor accounts. 1099s also need the total per payee, which comes from W-9s and vendor records. |
| `payroll` | Wage and payroll-tax accounts. The payroll provider's reports are the source of truth. |

## Changing a rule

1. Edit `FilingRules::all()`: when it applies, cadence, due rule, fee, portal, checklist and source.
2. Update this register in the same change, and bump `FilingRules::VERSION`.
3. Add a case to `tests/Feature/EntityFilingsTest.php`.
4. Note the change in `CHANGELOG.md` as *implemented*. Rule changes need human review, the same as tax rules.
