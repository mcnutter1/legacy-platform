# Changelog

## Unreleased — forecasting

### Added
- Home systems: appliances sold both ways (refrigerator, freezer, wine fridge, beverage center, ice maker, range,
  microwave, washer, dryer) record **Installation: built in / freestanding**. Built in is Dwelling (Coverage A) and freestanding
  is Personal property (Coverage C). Changing either keeps the other in step, and existing appliances were filled in from
  their current class.
- Insurance value as its own track, separate from market value (FMV). The latest accepted *replacement* or *insurance*
  valuation is the item's insurance value (`App\Services\Valuation\InsuredValue`). The Value tab shows it under
  market value: estimate vs. appraisal, the scheduled limits that name the item, and how far a limit falls short.
  Insurance values never count in net worth. The coverage matrix's Valuables section adds a Replacement value column
  and flags a scheduled limit below replacement value. It only treats a valuation made by appraisal as an appraisal,
  so preliminary estimates still prompt for a certified appraisal. "Record an estimate" now asks what the value is
  (market, replacement cost, or insurance appraisal / agreed value).
- Assisted NJ filing. NJ has no filing API for annual reports or sales tax (portal only; payroll has a registered bulk
  upload; returns need IRS e-file provider status). Each filing now shows the portal's fields in order with values
  and copy buttons, and uses the family's inbox address as the confirmation email. Authenticated agency confirmations
  (or trusted forwards) that name one open filing and a confirmation number mark it filed automatically, with amount,
  receipt and email filed to the business. Partial matches become decisions to review. The filing dialog also has
  "Check the inbox now".
- Business filings (*implemented, not verified*; see docs/ENTITY_FILINGS.md). Each business's and trust's filing
  calendar is generated from versioned filing rules (NJ annual report, Delaware LLC tax and franchise tax, Schedule C
  for single-member LLCs, 1065/NJ-1065, 1120-S/CBT-100S, 1120/CBT-100, 1041/NJ-1041, 1099-NEC, 941/940/W-2, NJ-927/WR-30,
  NJ ST-50/ST-51). It uses the entity's facts (state and foreign registrations, tax classification, owners, employees,
  contractors, sales tax), moves tax deadlines past weekends and federal holidays, adopts filings entered by hand,
  rolls forward once one is filed (and daily via `legacy:tick filings`), and retires generated filings that no longer
  apply. The entity's Filings tab shows what the business files and why, upcoming filings with fees, and a packet for
  each: checklist, the facts the form asks for, figures from the books (Schedule C lines, gross receipts, contractor and
  payroll spending), warnings, the agency portal and a worksheet PDF (`print/filing/{id}`). Statuses: to do, prepared,
  extended (with a new date) and filed (date, confirmation, amount paid, receipt). Nothing is submitted to an agency.
- Reports overhaul. Twelve packages (new: real estate portfolio, insurance review, benefits summary, action plan), each a zip with
  a formatted PDF report (headline figures, methodology, contents, every section as a labelled table with money, dates and
  percentages formatted; landscape when tables are wide), one CSV per section under `tables/` and a manifest with hashes; the
  PDF is also stored on its own and downloads directly (`POST reports/{id}/download` with `format=pdf`). Packages read through
  `ResourceService` and print names instead of ids. Existing packages now cover what the platform added: claims and loss history,
  the coverage matrix and recommendations, home systems and contents by coverage class, valuables and vehicles, loans and LTV,
  valuation history, improvements, property taxes and expenses, donations, pre-tax benefits, claim payments, fiduciary roles,
  trust terms, accounts and policies missing beneficiaries, and scenario assumptions. The Reports page asks for the tax unit,
  scenario, binder or person a package needs (CPA, retirement and emergency packages previously failed without them).
  Print to PDF now also covers insurance policies and claims (claim dossier includes the payout calculation).
- Insurance: Gaps & recommendations moved to their own Recommendations tab; every coverage matrix cell is the same size.
- Insurance claims page (`insurance/claims/:id`): a stage tracker (reported → opened → adjuster inspection → contractor
  assessment → estimates submitted → review → approved → paid → repairs & depreciation → closed, or denied/withdrawn) with
  a dated timeline and notes; contractor quotes; a line-by-line breakdown of what was claimed, covered, depreciated or
  denied and why, tied to the policy's coverage lines; payments; documents (also filed under the policy). The payout
  worksheet (`GET insurance/claims/{id}`) caps covered amounts at each coverage limit, subtracts the deductible (picked
  from the policy's deductible lines by cause of loss, flagging a hurricane deductible), separates recoverable
  depreciation, a public adjuster's fee, what's been paid, what's still to come and the out-of-pocket cost. *Implemented*;
  it is a worksheet from recorded figures, not the carrier's settlement. Claim status now follows the stage, and the paid
  amount rolls up from payments. Emailed attachments can be filed to a claim.
- Insurance coverage gaps (high and medium priority recommendations from the coverage matrix) are now action items under
  Insurance, on the home, asset, person or business they concern. The quick action opens the record's insurance tab or
  excludes the gap as not needed, which also removes it from the Insurance page. High-priority gaps rank as "soon" and are
  not emailed.
- **Policy › Who & what's covered reworked**: People, Homes & property, Vehicles & assets and Businesses sections, each
  with the standard Cards | Table toggle, clickable cards that open the record (photos for homes and assets, the top
  limits on each card), an Add tile and Remove. Businesses (LLCs, corporations) can now be linked to a policy
  (`insurance/policies/{id}/covers` accepts `subject_type: entity`); sections a policy kind normally needs show even
  when empty.
- **Policy Protection tab** (`GET insurance/policies/{id}/protection`, first tab on homeowners, flood, auto, boat,
  valuables and umbrella policies): each insured home's dwelling, other structures, contents, jewelry theft sub-limit,
  loss of use and liability limits set against what's on record — built-in systems, detached structures, freestanding
  appliances and the belongings stored there (Assets › Stored at), each listed with a link to the record. Vehicles and
  valuables compare the value limit to today's value or replacement appraisal; umbrellas compare the limit to net worth
  and list the underlying liability limits. The coverage matrix's recommendations for those items show alongside.
  Planning view only (implemented; the 1,500 jewelry sub-limit is the common HO-3 default when the dec page lists none).
- **Home and asset pages redesigned**: the summary card now holds the photo beside the name, value headline, status and
  loan chips and the key facts; a new first tab, **Value & loans**, merges value, valuations and loans — an equity
  stack chart (equity over what's owed, LTV labels, 5/10/20-year projection, table alternative), the AI estimate,
  the expected yearly change (now settable for homes and used by the forecast), each secured loan's payoff progress,
  and the valuation history and tools. Loans' past and projected balances follow their payment schedules. Migration
  `2026_12_03_000058_property_value_rate` (additive). Implemented and tested (`ValueEquityTest`); planning view.
- **Vehicle and boat specs & options** (asset page › Specs & options): trim, body style, drivetrain, engine, transmission,
  fuel, colors, title/accident history (vehicles); boat type, hull, beam, propulsion, engines, horsepower, trailer and
  storage (boats); and selected options & packages. **Decode VIN** fills make/model/year and specs from NHTSA's free vPIC
  service (VIN only, on request, proposal to review); boat HINs are decoded locally (model year, build month). **Find trims
  & options** asks Claude on Bedrock for the trims (with MSRP) and grouped option packages offered for the model year,
  to pick from. Specs feed the AI value estimate (never the VIN). Migration `2026_12_03_000057_asset_specs` (additive).
  Implemented and tested (`AssetSpecsTest`, NHTSA and the model faked).
- **Asset valuation engine** (`docs/ASSET_VALUATION.md`): every car, boat, ring, handbag, painting or other physical
  asset has a value today and an expected yearly change. Per-kind baseline curves (cars −20% then −15%/yr, jewelry and
  handbags lose the retail markup then appreciate, electronics −25%/yr…) work with no AI; optional AI estimates through
  AWS Bedrock (Claude Sonnet 5.5, instance role, `ASSET_AI_VALUATION_ENABLED`, off by default) return a value, range,
  confidence, yearly rate and rationale from descriptive attributes only — never names, serials, plates or locations —
  and are auto-accepted as market valuations unless a recent appraisal exists (then proposed). Re-value per asset and a
  30-day refresh (`legacy:tick asset_values`, job `asset.revalue`). Owners can set an asset's yearly rate. Asset pages
  show a Value card with history and a 5/10/20-year projection. All valued assets now join the forecast (vehicles plus a
  new *Personal property* class) at their own rate, so projected net worth and **projected estate values include
  jewelry, art, handbags and other belongings** (today's estate already counted them). Migration
  `2026_12_03_000056_asset_valuation` (additive). Implemented and tested (`AssetValuationTest`, `forecast.test.ts`) with a
  faked model; curves are rules of thumb (planning estimates), not verified against market data. **Outbound egress to
  AWS Bedrock — needs human review before enabling.**
- **Assets › Stored at**: physical assets record which home they are kept at (and where in it). Belongings of the
  personal-property kinds stored at a home count toward its personal property (Coverage C) estimate — on the property's
  Systems & fixtures tab ("Belongings stored here", added to the appliances against the policy limit) and in the
  insurance review's contents-limit check. Value: replacement appraisal → insurance appraisal → market value → cost;
  scheduled items are included. Vehicles, boats, trailers and aircraft record where they are garaged but never count.
  New asset kinds: handbags (treated as valuables), furniture & furnishings, electronics, clothing, sporting goods,
  tools, musical instruments. Migration `2026_12_03_000055_asset_stored_at` (additive). Implemented and tested
  (`HomeSystemsTest`); a planning estimate, not an insurance appraisal.
- **Institution rules** (Integrations › Institution rules, resource `institution_rules`): when a synced account's
  institution or name contains some text (optionally only from one provider), set its institution, rename it and pick
  the website its logo comes from — e.g. Monarch's "United Wholesale Mortgage" account → "Carrington Mortgage"
  (Carrington Mortgage Services). Rules apply when sync creates accounts, to existing accounts when a rule is saved or
  removed, and in the logo lookup; sync never rewrites names afterwards. Built-in logo websites cover long source names
  (E*TRADE from Morgan Stanley, Apple Card/Cash/Savings, Third Federal, Schwab) without a rule. Fixed alongside: the
  logo lookup stored its automatic search words as if the owner had typed them, so a later institution change never
  triggered a new search. Migration `2026_12_03_000054_institution_rules` (additive). Implemented and tested
  (`InstitutionRulesTest`).
- **Logos and photos across the app**: institutions, lenders, insurers, employers, vendors/contacts, loyalty programs and
  securities show their brand logo (initials when none); homes and vehicles show a photo on cards, tables and detail
  headers. Images come only from public sources — Logo.dev (keys set in Integrations › Logos & photos), Wikidata/Wikimedia
  Commons (logos and freely licensed vehicle photos, with license and attribution kept), the site's public icon, and
  Google Street View for homes (optional key; shown live, never stored). Nothing is generated. A background
  `media.resolve` job (no web-request fetching) downloads through `SafeFetch` (https only, public addresses on every
  redirect, size/time limits), re-encodes to WebP (logos lossless at up to 512 px; funds unknown by ticker get their fund family's logo) and de-duplicates; search hits are accepted only when they name the same organisation (no nicknames or people's names are searched); owners can pick another candidate, paste an image
  link, upload, change the search, or hide the image from the record's edit dialog (choices are never overwritten).
  Images are backed up to the S3 `media/` prefix. Migration `2026_12_03_000051_media` (additive). Implemented and tested
  (`MediaTest`).
- **AwardWallet integration** (Settings › Integrations): a read-only REST connection to the AwardWallet Business Account
  Access API fills each person's loyalty programs — balances, elite status and rank, progress to the next tier, lifetime/YTD
  points, expiring points, sub-accounts, the last 20 activity rows and gift cards/vouchers/certificates (new `voucher` kind).
  AwardWallet users and members are matched to people by name (or email), with a People mapping on the connection; unmatched
  ones are skipped and raised as a decision to review. Logins, PINs, sign-in links and full card numbers are never stored.
  Programs gain currency, value per point, estimated value (balance × value; defaults from The Points Guy December 2026
  valuations — estimates, kept out of net worth), tier fields, alliance and sync provenance (migration
  `2026_12_03_000052_awardwallet_programs`, additive). Program cards show tier, balance, value, expiring points and tier
  progress, with a total on the person's Programs section. New action items: points expiring within 90 days, elite status
  ending within 60 days and vouchers expiring, each with a quick action. Flag `FEATURE_AWARDWALLET_API` (default on).
  Implemented and tested against a faked API (`AwardWalletSyncTest`); not yet verified against a live AwardWallet account.
- Forecasting builds on the retirement plan: a **Retirement Plan** forecast mirrors the plan (created automatically,
  primary, can't be deleted), and any scenario that follows the plan keeps its *tweaks* — spending, retirement and Social
  Security ages, plan events, inflation, pay, contributions — across plan changes while everything else re-syncs
  (`overrides` in the scenario config; plan-made events have stable ids). A "Based on your retirement plan" card tunes
  spending (plan amount vs burn rate, ±%), retirement and claiming ages, lists each tweak (plan → this scenario) with
  reset, and scenarios can be made primary (the primary drives projected net worth and the estate view). Planning
  estimate; implemented and tested (`forecast.test.ts`).

### Fixed
- Insurance values are easier to find: an asset's summary card shows Market value and Insurance value side by side, and
  every asset and property Insurance tab opens with an Insurance value card (estimate or appraisal, scheduled limit,
  shortfall). "Recorded value" on homeowners-covered items now says Replacement value.
- A replacement or insurance value entered by hand no longer holds back the AI market estimate as a proposal; only a
  recent hand-entered *market* value does.
- AI asset valuations get the facts that matter for jewelry. Jewelry now has collection/model/reference, year and size
  fields (they were missing, so a bracelet's model never reached the valuer). The valuer is also given the item's
  retail / replacement price from the insurance track, and which papers are on file (certificate of authenticity,
  receipt, appraisal), never their numbers or contents.
- Breadcrumbs include every parent: key documents (section → person/asset/property → IDs or key documents), planning scenarios
  and runs (Scenarios & goals → scenario), estate runs (Detailed runs), equity grants (employer → Equity), paystub reviews
  (the paystub) and inbox messages (Email instead of a repeated Imports).
- Tab badges are accurate everywhere: a tab shows a count only when it lists records, and the count equals the rows in
  its table across all pages (new `GET r/{type}/count`, same filters and access as the list; `useTabCounts`). Fixed
  subset counts (rental expenses showed only unclassified ones, policy claims only open ones, entity filings only open
  ones) and hidden zeros. Programs: the program name is the first column next to its logo, and well-known airline,
  hotel, card, rental and membership brands map to their website so every program gets a logo. Tested
  (`ResourceCountTest`).
- Deleting a record (e.g. a job) showed "Not available" although the delete succeeded: the open page refetched the
  record it had just deleted. Queries about a deleted record are now only marked stale. Implemented and tested
  (`refreshAfterDelete.test.ts`).
- Account holdings failed to load ("Something went wrong"): record labels looked up the linked security with an owner-scope
  filter, but securities are workspace-wide and have no scope. Implemented and tested (`RecordLabelsTest`).
- Vehicle/boat studio photos showed their subject at very different sizes (a tightly cropped picture filled the card,
  one with wide margins looked small): photos on a plain light or transparent backdrop are now trimmed to the subject
  and re-centred at a fixed scale on a 16:9 canvas (a separate watermark and a cut-out's baked-in shadow don't count as
  subject), and every frame — cards, rows, headers — shows them whole on that backdrop colour. Real-scene photos keep
  their framing. Migration `2026_12_03_000053_media_backdrop` (additive). Implemented and tested (`MediaTest`).
- Debts › loan-to-value was blank for loans secured by an asset or property with no accepted valuation (e.g. a boat
  loan): the collateral now counts at cost / purchase price, as on the Assets and Real estate pages and the debt's
  financing card, and the LTV is labelled "at cost". Implemented and tested (`HoldingsOverviewTest`).
- Retirement projection paid mortgages off years early by counting escrow as principal: debts now amortize on
  principal & interest only, and escrow becomes the home's ongoing carrying cost (planning estimate; implemented and
  tested in `RetirementPlanningTest`).
- Portfolio no longer keeps positions a sync stopped reporting: a synced position missing from its account's latest
  snapshot is treated as closed (it was shown at its last price and flagged as a stale price). Manual positions still carry
  forward. Matches how net worth already valued accounts.

### Added
- Tabs scroll sideways naturally when they don't fit: the mouse wheel scrolls the strip, fades with ‹ › buttons show
  more tabs, the selected tab is kept in view, and arrow / Home / End keys move between tabs (roving tabindex).
- Backups record the size of the vault files held offsite (`backup_runs.vault_bytes`); Settings › Backups shows
  database and file sizes separately (vault files are copied once and shared by every snapshot, so a snapshot's own
  size is the database export only).
- Net worth history is cached per member (`NetWorthService::cachedHistory`): current while the date and a fingerprint of
  the input tables are unchanged; a stale copy is returned at once and recomputed after the response (`defer`). Home's
  summary cards wait for their 30-day trend so numbers and sparklines render together.
- Debt schedules rebuild history from recorded payments: a month with a recorded principal/interest split (statement,
  lender transaction export or a reconstruction) uses it, other months still assume the scheduled payment, and history
  starts at the first payment date. Debt detail marks rows *Recorded* vs *Rebuilt*. Implemented and tested
  (`DebtDetailTest`); not verified against a lender amortization table.
- Activity › Audit log names each event's record (e.g. the archived home system) with its picker detail, resolved when
  the log is read through the viewer's access (hidden records keep only type and id); the hash-chained metadata stays
  free of record content. Archiving a home system leaves its linked improvement on record (covered by a test).
- Investment charts show gains and losses: `TrendChart` takes a `baseline` (the period's starting value, or the prior
  close for 1D) drawn as a dotted line, with the value line and fill green above it and red below it, and the hover
  tooltip showing the change from it. Used by Investments › Value over time and a security's price and position charts.
- **Home systems & fixtures** (property › *Systems & fixtures*; [docs/HOME_SYSTEMS.md](docs/HOME_SYSTEMS.md)): a home
  inventory of mechanical systems, appliances and fixtures (`home_systems`) with warranties (`home_system_warranties`)
  and service history (`home_system_services`). A taxonomy of 87 kinds (`Taxonomy::HOME_SYSTEM_CATALOG`) supplies the
  category, typical life, routine service and interval, homeowners coverage class, capacity label and an installed
  replacement-cost band per quality tier. `GET properties/{id}/systems` returns each system's age against life,
  warranty cover, next service, lifetime service cost split into out-of-pocket and warranty-paid, replacement cost
  (record figure, else the price paid indexed forward, else an indexed catalog estimate) and actual cash value, totals by coverage class against the homeowners
  limits on file, and expected systems not yet recorded. Systems link to the improvement they came from (same property
  enforced) and to the unit they replaced (which is retired automatically); a logged repair puts a system back in
  service. Documents attach to a system and show under its property; emailed attachments can be filed to one.
  Action items: needs repair, service due, warranty ending, approaching end of life and an incomplete inventory, with a
  *Log service* quick action. The coverage matrix flags a contents limit below (high) or more than half used by
  (medium) the inventoried appliances, an other-structures limit below or more than 75% used by the recorded detached
  structures and yard equipment, and suggests equipment breakdown cover. MCP: `get_home_systems` tool and
  `home_inventory` / `estimate_replacement_costs` prompts (AI-researched replacement costs arrive as proposals with
  sources; no new server egress). Implemented; lifespans and price bands are rule-of-thumb references, not verified
  quotes.
- Automatic vesting (`legacy:tick equity_vesting`, hourly at :20; `EquityService::vestDue`): time-based tranches of
  active grants flip from scheduled to vested on their vest date (workspace time zone), and a grant with nothing left to
  vest becomes `fully_vested`; audited as `equity.tranches_vested` / `equity.grant_fully_vested`. Performance,
  liquidity and double-trigger tranches, and tranches dated after the linked job's end date, are not vested
  automatically — they surface as a `vest_confirm` action item with a Vested / Forfeited quick action. Regenerating a
  schedule now replaces untouched vested tranches instead of duplicating them, then vests what is already due.
  `grantValue` counts a tranche marked vested only from its vest date when valuing a past date, so net-worth history
  is unchanged.
- Record pickers: every field or menu that links to another record (generic forms, polymorphic subjects, and the custom
  menus for owners, accounts, loans, policies, coverages, cases, Vault documents, employments, debts and equity grants in
  forecasts) uses a searchable, keyboard-accessible `RefPicker`/`Combobox` (`components/refPicker.tsx`, `.dropdown`
  styles) showing a title and a detail line instead of record ids. Labels (`_title`, new `_subtitle`) come from
  `App\Resources\RecordLabels` for ~30 types (e.g. tranche: grant, type, vest date, units, condition, status, grant
  date; paycheck: employer, pay date, run kind, gross/net, period). Parent details are read through `constrain()`,
  sensitive fields are never used, and a label failure never fails the request.
- Reference context rules (Registry `ref_filters`, exposed as `ref_filter` in meta): pickers show only records that fit
  — an equity event's tranches of its grant and paychecks of the grant holder, a paycheck's/W-2's/estate document's
  "supersedes" of the same job/person, split parents and lot sources in the same account, improvements of the same
  property, parent scenarios of the same plan — and `ResourceService` rejects mismatches (422) and self-references.
- Delete a job (Employment › job › Delete): archives the employment with its roles, paychecks, benefits and equity
  grants, and unlinks W-2s/tax forms, insurance policies and Vault document links (those records stay). The dialog lists
  what will be affected (only records the reader can see) and points role changes at the same employer to Job history.
  The whole delete is refused (403 `dependents_not_writable`, no detail) if any attached record isn't writable by the
  caller; audited as `employments.dependents_archived`. The Add a job dialog carries the same role-change hint.
- Taxes & Returns: a **Deductions & exclusions** breakdown (`run.reductions` on `GET earnings/overview`, `on_return` on
  `GET tax/deductions`) that reconciles gross income to federal taxable income line by line — pre-tax payroll by type,
  Schedule 1 adjustments, income the return doesn't tax, standard/itemized deduction with Schedule A *paid vs counted*
  per category (SALT cap, medical AGI floor), QBI and Schedule 1-A; credits reported separately. The headline tile was
  relabeled from "Deductions & credits" (its value never included credits). The Deductions page shows the same
  breakdown so its bucket totals can be tied to the headline figure.
- How the calculation has changed (`GET earnings/changes?year=&unit=`): every completed non-strategy run for the tax
  unit with headline figures (refund/due, total tax, deductions & exclusions, taxable income) on a `TrendChart`, and the
  inputs that changed since the previous run, diffed from each run's stored `input_manifest` (no new tables). Recomputes
  with identical inputs and results are folded away. The chart is the shared `LineChart` on a full-year daily axis
  (Jan 1 – Dec 31, extended when a return is recalculated after year end) with month ticks (new `xTicks` prop), each day
  holding the latest calculation as of that day.
- Taxes & Returns layout: Income by source follows the summary cards; Year over year moved to Returns & filings
  (`GET earnings/history`).
- Engine trace nodes `scha.4` (medical above the AGI floor), `scha.10` (interest) and `scha.14` (gifts) — display only,
  no change to any computed value.
- Print to PDF on property, rental, asset, business and employment pages (`GET print/{property|asset|business|employment}/{id}`):
  a Dompdf report rendered on request with headline figures, fields grouped by topic, and related records (key documents,
  recorded instruments, owners, loans, coverage, valuations, improvements with totals, expenses by year, roles, benefits,
  grants, recent pay, tax forms, linked documents). Reads go through `ResourceService`, so it prints only what the reader
  can see; each print is audited (`report.printed`).
- Emailed imports (Imports › Email): each member gets an address per privacy scope they can file to
  (`name+workspace+scope@legacy.mcnutt.cloud`). SES (spam/virus scan, SPF/DKIM/DMARC) stores the raw message in S3 and
  notifies SQS via a KMS-encrypted SNS topic; `legacy:tick inbound` polls with the instance role and queues an
  `inbox.parse` job (Python `mail.parse`, no network) that holds attachments in the vault (`documents.inbox_pending`,
  scanned, hidden from the Vault list) until the member files them (title, type, year, record link) or dismisses the
  message. Mail from senders not on the address's list or failing DMARC is held. MCP: `inbox.read` scope with
  `list_inbox`, `get_inbox_message`, `get_inbox_attachment` (file contents after a clean scan), and
  `file_inbox_attachment` / `dismiss_inbox_message`; prompt `process_inbox`. AWS setup: `deploy/aws/INBOUND_EMAIL.md`.
- Property cost basis (`GET properties/{id}/basis`, Improvements tab and the property header): purchase price +
  closing costs + improvements still in place − depreciation through last year (rental kinds only), with the gain at
  the current value; a primary residence notes the §121 exclusion without applying it. *Implemented* (feature test),
  not reviewed by a tax professional.
- Improvements have a `project` (grouped with subtotals in the list) and a `contractor_id` (contact); contacts gain
  `contractor` and `vendor` kinds.
- Vault documents link to individual improvements (`subject_type=improvement`; also filed under the property), shown in
  each improvement's dialog. Rentals keep the property's Improvements tab, and each improvement can be left out of
  depreciation (`depreciate`), with the excluded ones listed on the Depreciation tab.
- Assistant file uploads without base64: tools that take a file (`upload_document`, `submit_paystub_values`,
  `attach_paystub_copy`, `start_paystub_intake`) return a one-time `PUT /upload/{token}` URL bound to the member, app,
  scope and purpose; the SHA-256/size the assistant gives is verified on arrival (base64 submissions too). When the
  sandbox has no network, `send_upload_chunk` fills the same URL in ≤ 6000-byte chunks, each SHA-256-checked.
- Strict validation of assistant submissions: paystubs are rejected with field-level errors for unknown fields, bad
  numbers or dates and any failed check (only net_components/ytd_progression can be acknowledged with a reason);
  record proposals (IDs, policies, registrations…) run the full apply-time validation (`ResourceService::preflight`).
  Corrected paystub drafts replace earlier unapproved ones. MCP prompts `file_paystub` and `file_document`.
  *Implemented and tested (`OAuthMcpTest`).* Needs human review (new unauthenticated capability endpoint).
- Loan payment tracker (Debts › Payments, and each debt's Payments tab): bank-matched and recorded payments counted
  toward the nearest due date per month (paid, partly paid, due, late, not found), the usual monthly amount and the next
  payment. Upcoming skips a payment already made early.
- Property tax payments from the bank: outflows to the property's municipality (Monarch) settle the quarter(s) they
  cover, allowing up to 15% late interest; an unpaid installment is marked paid with a property-tax expense on the
  bank date. The property Taxes tab shows collector (portal), bank and escrow status per quarter; escrowed quarters
  no longer raise "due" action items. *Implemented and tested (`LoanPaymentsTest`); not yet verified against a full
  year of bank history.*
- Server Manager helper (`/srvmgr/helper`): signed-only requests with replay protection, gated Ed25519 pairing
  (manager-signed unlock + claim, app-signed enrollment payload, secret encrypted at rest), health/stats/components,
  read-only commands and maintenance mode. *Implemented and tested; pairing to be completed by the operator.*
- Passkey sign-in enforced: the signed McNutt Cloud callback's `amr` must include every method in `AUTH_REQUIRED_AMR`
  (production `passkey`), otherwise sign-in is denied with `passkey_required`; methods are recorded on `auth.login`.
  The authenticator prompt right after sign-in is removed; the TOTP step-up is asked only by privileged actions.
  Needs human review (SSO).
- Key custody with AWS KMS. `APP_KEY` and the vault root key can be sealed into a KMS-encrypted keyring
  (`KMS_SECRETS`, `legacy:kms-seal`, `mcnutt-legacy-kms-seal`), unwrapped by the instance role at boot and cached in
  tmpfs for an hour; offline escrow (Argon2id) and `legacy:kms-recover` for disaster recovery. *Implemented; tested with
  a local KMS stand-in; not yet enabled in production.* Needs human review (key custody, deploy).
- Confidential fields sealed at rest: `Registry::CONFIDENTIAL` (notes, contact details, medical details, estate terms,
  ID/document details and history, extraction results, locations of originals and more) are encrypted with the
  KMS-held key; reads tolerate plaintext and `legacy:seal-fields` (hourly) seals existing and imported values. Columns
  widened to text (migration 000043). *Implemented; tested.*
- Offsite snapshots to S3: hourly encrypted table exports (per-snapshot KMS data key + SSE-KMS, Object Lock), incremental
  vault copies, daily verification, weekly restore drill into scratch SQLite, element restore (Settings → Backups &
  restore, with deleted child records) and bulk restore (`legacy:restore`). AWS setup in `deploy/aws/`. *Implemented;
  tested against a local store; needs the AWS setup to run.*
- Business pages. Businesses (LLC, corporation, S/C corp, partnership, sole proprietorship) open at `businesses/{id}`
  with Overview, P&L, Taxes (Schedule C view, tax forms, classification history), Transactions, People & roles,
  Ownership, Filings, Insurance and Documents. The P&L (`GET businesses/{entity}`, `BusinessService`) is cash basis by
  account, by month with the same period last year, or by year; draws and balance-sheet lines are left out. The
  Businesses & rentals page (now `businesses`) shows summary cards or a table; businesses no longer appear in the
  People & entities list, and old entity links redirect. *Implemented; feature-tested.*
- Claude connector (MCP) can file documents. A new `upload_document` tool (new `docs.attach` scope) stores a shared file
  in the vault, quarantined and virus-scanned. `propose_record_change` gains `renew` for key documents and
  `attach_document_ids`. Identifier fields read from a document are sealed in the proposal and never returned. Applying
  links the file to the record's person, asset, property, policy or entity, sets `document_id`, and flows key-document
  values (plate, expiry) to the parent. Nothing changes before approval. *Implemented; feature-tested.*
  Needs human review (connector write path).
- Key documents. Assets and properties get special documents like people's IDs: new `asset_documents` (registration,
  title, inspection, appraisal, grading report, warranty…) and `property_documents` (deed, owner's title policy, closing
  disclosure, survey, elevation certificate, rental permit…). The taxonomy now defines, per kind:
  - fields and labels, plus `details` (kind-specific extras kept in JSON);
  - `single` kinds: one current record, a second gets a 409 asking you to renew;
  - `expected` kinds per asset/property kind or stage of life, shown as a checklist;
  - `flows`: a registration's plate, state and expiry go onto the vehicle, and an elevation certificate's flood zone
    onto the property.

  `POST key-documents/{type}/{id}/renew` moves the current details into `history` (numbers masked, the scan's Vault
  version kept) and applies the new ones. A new scan is saved as a new version of the same Vault document. Each key
  document has its own page (details, validity, scan, history, Renew). Assets and properties get a Key documents tab;
  people get separate IDs & vitals, Documents and Programs tabs. Expiring asset and property documents are action items.
  *Implemented; feature-tested.*
- People › Programs: `person_programs` for frequent-flyer, hotel, car-rental, card-rewards and membership programs. The
  member number is encrypted and needs identity access; status, balance and expiry are tracked per program.
- Pick-lists: `Options` (US states, countries, colors, conditions, common ID issuers and loyalty programs). Registry
  `options` (strict: select, validated) and `suggest` (typed with suggestions) are used for states, countries, vehicle
  color and condition, citizenship, work state and jurisdictions. A document's "What it is" is now a dropdown of the
  record's key-document kinds and common roles (with Other…), and it sets the document type. New vault types:
  registration, inspection, certificate, license, permit, survey, manual.
- Insurance › Coverage: exclude a recommendation (with an optional reason) for the whole household. Its matrix cell then
  reads as not needed, and you can restore it from the "excluded" list. Exclusions are stored as dismissed
  `review_items`, so they never show as action items. Properties gain `flood_zone` (FEMA zone) and `flood_risk`. Zone X
  / minimal risk makes flood cover optional, A/V zones raise a high-priority finding, and moderate or unknown stays
  medium. *Implemented; feature-tested.* New migration (additive).
- Insurance makeover: a Coverage tab (now the default) with a coverage matrix. Each home, vehicle/boat, person, the
  household's liability and cyber/identity exposure, and each valuable is checked against the coverages that area
  needs. Cells read Covered, Partial, Gap, Confirm or Optional, with the limit, deductible and policy. A prioritised
  "Gaps & recommendations" list covers: no flood or water backup, unconfirmed short-term-rental cover, uninsured
  motorist below liability, no umbrella or an umbrella below net worth, excess UM, life under 10× salary or
  employer-only, no disability, long-term care from 40, unscheduled valuables and stale appraisals, and missing cyber
  or identity coverage. Policy checks moved into this tab; the page summary is now a stat panel with a coverage-gaps
  count. `GET insurance/matrix`. Rules of thumb only, not advice. *Implemented; feature-tested.*
- Snowball: saved account balances now include cash and margin debit from the portfolio summary (the portfolio list
  values only positions), so balance history matches holdings.
- Real estate › Purchase scenarios: model a home or rental you're considering without owning it (new
  `property_scenarios`, not in net worth). Start from the address lookup (NJ parcel, assessment, last year's tax, last
  sale, value estimates where configured) or manually; then price, closing costs, renovation and furnishing; mortgage
  vs. cash, down payment, rate, term, points, interest-only and PMI to 78% LTV; tax, insurance, HOA, maintenance and
  utilities; long-term (rent, vacancy, management, leasing) and short-term (nightly rate, occupancy, stays, cleaning,
  platform and management fees, owner nights) rental economics side by side; a year-by-year hold with depreciation
  (27.5 years; 39 for average stays of 7 nights or less; furnishing over 5), rental tax at your marginal rate (losses
  not credited), sale with recapture and capital gains (home-sale exclusion for personal use), IRR, cap rate,
  cash-on-cash and debt coverage; a payment grid by down payment and rate; buy vs. rent; comparable sales from the tax
  list; and "Mark as purchased" to create the owned property. Planning projection in floats. *Implemented; model
  unit-tested (vitest), endpoints feature-tested.* Not tax or investment advice.
- Investments, second pass: five tabs (Overview, Holdings, Performance, Income, Opportunities). Holdings now has a
  holdings map (treemap sized by value, grouped by sector, asset class or account, coloured by today's move or total
  gain; click to open a security), then positions, allocation and the securities master & valuations (formerly
  "Securities & data"). The Dividends page moved into Income (`portfolio/dividends` redirects). Summary figures sit in
  one panel (value leads, the rest two-up on phones). The owner scope selector sits top right, level with the page
  title (new `PageHeader` `scope` slot), on Investments, Net worth and security pages.
- Investments redesigned around tabs (kept in the URL as `?tab=`): Overview (value over time, at a glance, largest
  holdings, today's movers, pre-open, top opportunities), Holdings, Performance, Allocation, Income, Opportunities
  (buy the dip) and Securities & data. The summary stats stay above the sticky tab bar. On phones the stats scroll
  sideways, the tabs scroll without a scrollbar and holdings show as cards with a sort menu.
- Buy the dip, reworked: a dip is now measured from each holding's own three-month peak (depth, trading days, the low
  and any bounce) and how unusual the fall is for that stock's normal volatility (standard deviations). Each
  opportunity on Investments shows the fall, a six-month chart with the 50/200-day averages and the dip shaded, the
  reasons, cautions, what getting back to the high would be worth on the shares held, and analysts' target; the
  security page's checklist gets the same chart. *Implemented.* Not advice.
- Investments › Buy the dip: held stocks and funds scored on transparent checks from delayed daily prices (sharp down
  day, pullback from the 52-week high, 14-day RSI under 30, below the 50-day average, rising 200-day average, analyst
  upside), with cautions for falling knives and large positions; a card on Investments and a full checklist on each
  security. *Implemented; RSI unit-tested.* Not advice.
- Security pages show analyst consensus for single stocks: 12-month price targets (low/median/average/high) drawn
  from today's price, the buy/hold/sell mix and recent rating changes. **New outbound call** (needs review): the
  existing Yahoo Finance host plus `fc.yahoo.com` for the session cookie/crumb; only ticker symbols are sent; cached
  12 hours; `MARKET_ANALYSTS_ENABLED=false` turns it off.
- Mobile: larger menu and dialog close buttons (44px), long text wraps instead of widening the page, grid/card
  children may shrink, and chart hover cards stay inside the chart.
- Retirement projection (engine 1.1.0): each year's new cash surplus beyond a reserve (the minimum cash, or six months
  of spending and taxes if more) is invested in the largest taxable account (or a new one in the household's mix), with
  its cost basis, instead of piling up in cash. Years between the last paycheck and Social Security or 401(k) income are
  then paid by selling those investments, with capital-gains tax, rather than an untaxed cash pile. Rows report
  `invested_surplus`. Debts keep their own payment schedules into retirement (unchanged). *Implemented; pytest case
  added. Planning projection; floats.* Re-run plans to see the change.
- Spending overlays: the retirement cash-flow chart draws spending (incl. debt payments) and spending + taxes over the
  income bars; Forecasting's cash-flow chart draws total spending above the line against income.
- Today's / future dollars is one page-level toggle on Retirement, Forecasting and Estate.
- Exit value models can value the company as EBITDA × multiple (new `ebitda`, `ebitda_multiple`; used ahead of
  ARR × multiple when no company value is stated). The exit panel adds an EBITDA mode with enterprise value, equity
  value, MOIC and implied ARR multiple, a payout sensitivity across ±2 turns of multiple, and value ranges that scale to
  the company (previously fixed at $1–8B). Profits interests (MIU, profits interest) are valued above their
  participation threshold, and in Forecasting pay out only at the exit (model's expected exit year), net of the
  threshold, taxed as capital gains. *Implemented; unit-tested with fictional figures.*
- Retirement › Cash flow: income by source for any year (paychecks, Social Security, pensions, other income, windfalls,
  dividends and interest, sales of taxable investments, 401(k)/IRA including RMDs, Roth, HSA, cash savings, shortfall),
  with monthly amounts and shares, in today's or future dollars; the chart stacks the same sources. The projection now
  reports `cash_draw` (cash spent beyond income and withdrawals; attribution only, no balance changes). Dividends are
  estimated from the taxable holdings' current yield as the part of taxable withdrawals they cover. *Implemented; the
  engine output change is covered by a pytest case.*
- Estate debts: the outlook lists each debt it deducts (projected balances, plus today's balance of debts left out of the
  forecast, such as credit cards). The survivor view has a "pay off debts" option (on by default): the year after the
  death the forecast pays off the mortgage and other loans from the insurance and savings, and the payments stop.
- Jobs that haven't started yet show as upcoming ("Starts …") and stay out of current pay, the forecast seed and the
  current-jobs totals until their start date.
- Life policies show their coverage schedule and coverage summary like other policies (riders and conversion or renewal
  terms show their description under the line). Death benefits in the estate outlook and survivor view show the full
  amount paid in the year of death next to the today's-dollars figure, instead of only the inflation-adjusted value.
- Permanent life insurance projection (Insurance › policy › Cash value): a monthly roll-forward of the account value from
  the latest statement (premium charge, fees and riders, cost of insurance on the amount at risk rising with age, credited
  interest) with the surrender charge grading off, return-of-premium windows and lapse protection, at the current,
  guaranteed or any rate; a surrender table (value, premiums paid, taxable gain under IRC 72(e), tax, what you keep, death
  benefit given up); and new policy terms (`credited_rate`, `guaranteed_rate`, `premium_load_pct`, `monthly_policy_fee`,
  `monthly_coi`, `coi_growth`, `surrender_charge_ends`, `rop_anniversaries`, `lapse_protection_to_age`) with a fit of the
  cost-of-insurance increase to an illustration. *Implemented and unit-tested; a planning estimate in floats, not the
  carrier's illustration.*
- Forecasting: life policies are in the seed. Cash values count in net worth ("Life insurance cash value") and grow with
  the projection; a new "Surrender a policy" event pays the after-tax surrender value and stops premiums; the death benefit
  is paid to the survivor (income-tax-free) the year after the insured's plan ends, unless a trust or other beneficiaries
  get it. Accounts linked to a policy are forecast as the policy, not twice. The estate outlook follows: surrendered and
  already-paid policies no longer count at the second death.
- Estate outlook "If only … died": one spouse dies in a chosen year; shows what the survivor keeps and inherits, insurance
  paid, the unused exemption to carry over (Form 706 / portability), the survivor's net worth against the plan, the first
  year on one income, whether money lasts, and what the children receive at the survivor's death.
- Detailed estate model: a survivor summary for each surviving spouse (already owned, received by mechanism, life
  insurance, spousal-rollover amounts, DSUE); cash value of a policy the decedent owned on someone else's life is included
  (IRC 2033). Quick setup adds "Only … dies" scenarios and any missing death orders. *Implemented; pytest cases added.*
- Taxes & Returns: one sidebar entry replaces Earnings Overview, Tax, Deductions and Dividends & income. `tax` is now the
  overview (tax position, links into each sub-section, income by source, payments, year over year); tabs move between
  Overview, Investment & other income, Deductions and Returns & filings (`tax/returns`: tax units, runs, residency, rule
  packs). `earnings` redirects to `tax`. The income page always shows the Dividends / Interest / Other income tiles, and
  the overview's investment and other-income rows link to it.
- The Deductions and income tabs drop their "Sync Monarch" buttons and show when each connection last synced, with a
  link to Integrations. Scheduled and manual syncs run the same job, which already ingests deductions and income and
  reconciles dividends.
- Action items gain categories (Tax, Property & assets, Insurance, Family & IDs, Estate & entities, Work & equity,
  Accounts & data, Tasks & decisions; decisions use their domain) with a filter on the Action items page. New tax
  to-dos, due on the filing date (missing information until then): donation receipts for $250+, Form 8283 details over
  $500, registration fees whose deductible part isn't set, property expenses still "undetermined", and each missing
  input from the latest tax run for the year being prepared.
- Donated goods (Tax › Deductions): record Goodwill-style drop-offs item by item — category, item, condition, quantity —
  with a built-in thrift-store value guide (editable), worn items at $0, and the Form 8283 / $250 acknowledgment / $5,000
  appraisal checks. The year's total feeds Schedule A non-cash gifts (`GET/POST tax/donations`, `PUT/remove`).
  *Implemented and tested; guide values are planning estimates, not IRS values; not CPA-verified.*
- Rental tax accuracy (IRC 280A): one day counter for the tax run and the Businesses page; family paying fair rent for a
  vacation, discounted stays and donated stays now count as personal days (their rent is still income) — new stay kinds
  "Family, fair rent as their main home" (rental) and "Discounted stay" (personal); overlapping stays and use-log days
  count once. Vacation homes follow Pub. 527 Worksheet 5-1: rental-only costs (platform, management, advertising,
  turnover cleaning) are fully deductible with interest/taxes, operating costs then depreciation are limited to the rent
  left, and their carryovers are tracked separately. Bolton applies only to interest and taxes over the days in the year
  (366 in leap years) and both methods are reported. Property elections for the allocation method and active/material
  participation; new expense categories for turnover cleaning and casualty losses. The property's "Rental tax treatment"
  tab shows the day breakdown, use ratio, personal-use limit, elections and the worksheet. *Implemented with golden tests
  (runners/tests/test_tax.py); not CPA-verified.* **Changed:** existing "family fair rent" stays move from rental to
  personal days.
- Investments drill-downs. Every holding (Positions, Largest holdings, movers on Home and Investments, an account's
  Holdings tab, Top payers, search) opens a security page (`GET portfolio/securities/{symbol|id}`, owner-scoped):
  value, live day change, unrealized and total return, price chart (1M–Max) with your average cost, price and
  total returns (1M–5Y), position value over time, every account holding it, tax lots (short/long-term, date each turns
  long-term), activity, and dividends (per-share history by year, payments, frequency, growth, raise streak, next
  estimated ex-date). New Dividends page (`GET portfolio/dividends`): next/last 12 months, yield and yield on cost, YTD
  vs last year, income-weighted growth, monthly/yearly income chart, estimated upcoming payments, income by sector, asset
  class, holding and account. Holdings are searchable from the top bar with suggestions as you type. Per-share dividend
  and price data are delayed, unofficial Yahoo Finance data; growth and upcoming dates are estimates (implemented and
  tested with fixtures; not verified against statements).
- Equity grant type "Common Stock" (shares held outright): all units count as vested unless tranches are entered, value
  is units × price, the strike field is the price paid (lot basis), and the equity model estimates tax on the gain at the
  long-term rate (implemented, pytest golden case; not verified against a filed return). Coded values now show proper
  names everywhere (e.g. "Restricted Stock Units (RSU)", "Married Filing Jointly") instead of abbreviations.
- Schedules: every scheduled puller has an Edit dialog (interval, fire time in Eastern, pause) and a "Last status" with
  what the run changed (the counts each sync reports) plus an expandable list of the last 10 runs. Property tax-portal
  refreshes moved here as their own schedules (job `property.tax_portal`, default daily 06:00 ET; `PATCH
  schedules/tax-portals/{id}`, `POST schedules/tax-portals/{id}/run`); the portal link and "Refresh now" stay on the
  property, and manual refreshes appear in the run history. Data sources gain `sync_at` and `schedule_paused`. Both
  schedulers now tick every 5 minutes. Implemented and tested; fire-time timing verified only in tests.
- MCP connector for Claude/ChatGPT as a front end: new read tools (`get_daily_briefing`, `get_holdings`,
  `get_insurance_overview`, `get_market_today`, `get_earnings_and_tax`, `list_action_items`, `list_upcoming`) and a
  `records.read` scope with `describe_record_types`, `search_records`, `list_records`, `get_record` over every scoped record
  type (sensitive fields and identifiers never returned). `propose_record_change` takes a structured create/update/archive
  that is validated against the registry and applied from Action items with one click (`POST review/{id}/apply`, as the
  approving member, with an edit-version conflict check). `alerts.read` now covers every area's action items; clients
  that request no scopes are offered all of them at consent.
- Home is now a daily heads-up: a briefing (today's investment move or the futures outlook before the open, the headline
  behind the biggest mover, net worth change and its main driver, what needs you, tax projection moves, stale sources),
  trend lines and month-over-month change on the four headline numbers, today's portfolio line with the holdings moving
  it, "What's moving" headlines (`GET market/news`: Yahoo Finance search for up to four held symbols moving ≥1%, chosen
  server-side, plus the S&P 500; titles are plain text, links only https, cached 30 min; `MARKET_NEWS_ENABLED`), and a
  balance sheet with composition bars and 1-month / 1-year change by category. Recent activity was dropped.
- "Pull county records" now covers Ocean County parcels (implemented, verified against one live parcel): the Board of
  Taxation tax-list detail supplies the assessment history, sale history (book/page, deed and recording dates, price)
  and blank building facts (year built, living area). Tax-bill and manual tax years are only filled, never replaced,
  and last-year taxes are reported but not stored (the page doesn't say which year they belong to). The Ocean County
  Clerk index needs reCAPTCHA, so instrument numbers aren't looked up; the property links to the Clerk's public search.

### Fixed
- Employment bonus target, 401(k) deferral and employer match (and job-history bonus targets) were plain numbers in the
  form, so "50" was saved as 5000%. They're now percentage fields stored as fractions, and existing values above 1 are
  converted (`50` → `0.50`). This also corrects target-bonus estimates in pay, Retirement and Forecasting.
- Investments allocation showed most holdings as "Unclassified": synced instruments carry no asset class. An
  `AssetClassifier` now infers it from kind, name and sector (money market/T-bill → cash, bond/CLO/income → bonds,
  international/emerging, long/short/buffer/market-neutral → alternatives, stocks and equity funds → U.S. equity);
  an asset class set on the instrument still wins. Retirement allocation assumptions are unchanged.
- Repeated authenticator prompts during one sign-in: overlapping requests rewrote the unlocked session and dropped the
  step-up timestamp. Verification is now also kept server-side per session id, so it lasts until sign-out or session end.

### Implemented
- Standard taxonomy of record kinds (`App\Resources\Taxonomy`): IDs & vital records, estate documents, Vault documents
  and assets each declare per kind which attributes apply, what they're called ("SSN (last 4)", "Date of marriage",
  "Witnesses", "VIN"), which are required (a passport's expiry, a W-2's tax year) and input hints. Forms show only the
  chosen kind's fields; the API enforces required fields and formats; ID cards show the kind's own attributes; the
  Add document dialog lists every document type and asks for the tax year on tax documents.
- Review inbox merged into Action items: open review decisions (extracted values to approve, carryforward
  proposals, estate issues, assistant proposals) are action items with approve/confirm/resolve/dismiss in the dialog,
  and a Resolved tab keeps the history; `/review` redirects. Former alert-only rules (equity grant expiry, 83(b)
  deadlines, stale data sources, RMDs, property tax installments, stale property values) are now action items too.
- Action items notify: `legacy:tick alerts` now runs hourly and, per member, sends an in-app notification and email
  (per notification preferences, quiet hours and digest) when an item becomes due now, once per item and due date,
  linking to `/w/{workspace}/actions?item=…`; snoozed items are skipped. The old fixed alert rules are replaced.
- Document cards show a preview of the file (first page of a PDF, or the image), with a larger one in the document
  dialog. Previews are built after the virus scan (`document.thumbnail` runner using pypdfium2 for PDFs, GD for images),
  stored encrypted with the file's own key, and served from `GET vault/documents/{id}/thumbnail` under the download rule.
  Existing files: `artisan legacy:vault-thumbnails`.
- One documents section everywhere (`DocumentsSection`): people, entities, assets, real estate, jobs, and now debts and
  accounts (new Documents tabs; debts also show their recorded mortgage and 1098s). Cards | Table like IDs & vital
  records, click a document to rename what it is, unlink it or open it, and Add to upload (with crop) or link from the Vault.
- Action items: renewals and expirations (IDs in their renewal window, policy terms, vehicle registrations, estate
  reviews), money and paperwork due (estimated tax, filings, tasks) and missing info (no current value, no policy
  document) are generated from the records (`GET action-items`), grouped Due now (overdue or within 14 days), Due soon
  and Missing info on Home, a new Action items page, and person/asset pages. Each opens a quick action — renew with new
  dates and a new scan or declarations (the old file stays linked), mark paid/filed (scheduling the next recurring
  filing)/done/reviewed — and can be snoozed per member until a date (`action_snoozes`).
- Record lists switch between Cards and Table (choice remembered per record type); clicking a card or row opens it to
  view or edit, and an Add tile sits at the end of the cards. IDs & vital records are one card list (expiry chip,
  renewal and passport-travel warnings, last 4, scan on file) shared by a person's IDs tab and Family › All records.
- Documents on assets, properties and jobs: a Documents tab lists everything for the record (`GET vault/linked`) —
  files linked directly plus those attached to related records (recorded deeds, ownership and valuation evidence, the
  insurance policy covering it, ID scans and estate documents for people, W-2s and employer policies for jobs). Drop
  files there (images can be cropped first), link one already in the Vault, or unlink. People and entities use the same list.
- Kind-specific asset attributes: vehicles track VIN, plate, registration, color and odometer; boats hull ID,
  registration number, length and engine hours; aircraft tail number and airframe hours; jewelry metal & stones and
  certificate; art artist, title, medium and dimensions; wine producer, vintage and bottles. Forms show only the fields
  for the chosen kind, with the kind's own labels. Vehicle VINs must be 17 characters without I/O/Q (trailers 5–17);
  schedule imports leave an invalid VIN blank instead of failing.

### Implemented
- People & entities reworked into views: Overview, Family map (generational tree with couples side by side and
  children under their parents; + on anyone adds a relative), Households (address cards with members added or removed
  in place), Advisors & contacts (grouped by role, with where each is named as guardian, executor, attorney or doctor),
  Who owns what (the ownership editor from Net worth) and All records. "Add relative" (`POST family/relatives`) creates
  a new person or links an existing one with a chosen relationship, optionally to a co-parent too, and skips pairs
  already related; it's also on each person's profile, where relationships can be removed.
- Attach documents from any form: fields that hold a Vault document (ID scans, estate documents, W-2s, policies,
  grants, evidence) take drag-and-drop, browse, paste or a phone photo, or pick an existing Vault file. Images open an
  editor first: crop (free, ID card, letter, square; mouse, touch or keyboard), rotate, flip and clean-up looks
  (enhance, grayscale, black & white), saved as JPEG. The Vault and paystub uploads use the same drop zone and editor.
- People & entities is a family-office directory: an overview (readiness, IDs expiring or expired, filings and estate
  reviews needing attention, person and entity cards) and a page for each person and entity.
  - Person: profile, family, a life-stage checklist (IDs, will, POA, healthcare proxy, beneficiaries, guardian for
    minors, college plan), IDs & vital records (`person_documents`: passports, licenses, cards, certificates,
    trusted-traveler; last 4 only, encrypted, identity-redacted; renewal windows by type and a 6-month passport
    warning), linked Vault documents (`document_links`), medical & emergency info (`person_medical`, identity-redacted),
    health coverage, money & work (net worth share, accounts held for them, beneficiary designations, jobs with
    benefits, entity roles), insurance (including employer plans), estate roles, Social Security (benefit by claim
    age, credits, earnings record) and, for children, education history and a college plan (`college_plans`;
    cost inflation, aid, 529/UTMA balances via the new `accounts.beneficiary_person_id`, monthly saving needed).
  - Entity: details, people and roles, owners and holdings, policies, filings, trust terms and documents.
  - Alerts for IDs entering their renewal window; filing alerts link to the entity.
  College cost defaults are approximate College Board 2024-25 averages and editable. Implemented; not verified.
- Equity for private-equity-owned employers: exit value models (`equity_exit_models`: invested capital, entry price
  per share, company value or ARR × multiple, net debt, ARR plan, performance MOIC hurdle and below-hurdle vesting).
  Value per share = entry price × (company value − net debt) ÷ invested capital; it prices grants when there's no 409A.
  Tranches carry their own strike (repricings), performance/liquidity tranches are contingent until vested, and the
  job's Equity tab has an exit calculator (company value slider or ARR × multiple, value by date, sensitivity table).
  Implemented; verified against the source spreadsheet's vested counts and exercise cost (performance options differ:
  the spreadsheet subtracts the full strike cost below the hurdle, this counts strike only on options that vest).
- Employment replaces Payroll and Equity: a list of jobs (current cards, past jobs, equity not tied to a job) and a page
  per job with Overview (salary over time, pay today), Job history (`employment_roles`), Pay & paychecks (pay by year,
  paystub upload, approval queue), W-2s (linked forms vs paycheck gross, with same-payer W-2s offered for linking),
  Benefits & insurance (`employment_benefits`, employer policies) and Equity (grant cards with vested/unvested value,
  next vest, scenarios, company valuations). `GET employment`, `GET employment/{id}`. Old `/payroll` and `/equity`
  routes redirect; grant pages moved to `employment/grants/{id}`.
- Insurance policies and W-2s can be linked to a job (`employment_id`). Linked policies count as employer-sponsored,
  show "through {employer}" on Insurance, and in the Estate outlook their coverage ends when the job's end date passes.
- Investments: today's change, position prices and a new "Movers" card (up most, down most, biggest dollar moves)
  use delayed quotes for held tickers (`GET market/quotes`, Yahoo Finance, every minute while the market is open),
  with an as-of time on the card; mutual funds without intraday prices are listed as not quoted.
- Net worth, Accounts and Investments share one value-over-time chart (`TrendChart`) with range toggles.
- Investments shows "Futures before the open" only while CME equity index futures trade and the U.S. cash market is
  closed (Sun 6 pm – Fri 5 pm ET, excluding 9:30–4 and the 5–6 pm break): S&P 500, Nasdaq-100, Dow and Russell 2000
  futures (delayed Yahoo Finance quotes, cached 60 s, `MARKET_FUTURES_ENABLED`) and an estimated opening move for the
  selected portfolio, mapping each holding to the index that best tracks it. Orientation only; not verified.
- Net worth and Investments can be scoped to the family or any set of people. Items with a recorded owner count by
  their ownership fraction; items without one are split evenly among the adults selected (flagged, with a
  "Who owns what" dialog to record owners). Selecting everyone equals the family view.
- Retirement uses current pay: a shared pay profile (`PayProfile`) annualizes this year's regular pay from paycheck
  year-to-date (pay frequency read from the pay period), takes this year's bonus and RSU income, projects take-home,
  and sets 401(k)/Roth 401(k) deferrals at this year's pace within the §402(g) limit plus catch-ups. It pre-fills the
  retirement setup, shows on Retirement ("Pay today"), drives plan runs and Forecasting take-home and contributions;
  pay that matches payroll isn't saved, so the plan keeps following paychecks.
- Forecasts take more from the plan: pay entered in the plan (take-home scaled to it), raises, account
  contributions and employer match, other income streams (after a flat tax), the market outlook as growth by account
  type, and retirement spending phases (retirement % and slow-downs) in place of the default retirement extras.
- Forecasts build on the retirement plan: new and existing scenarios follow it by default and re-sync automatically
  when it changes (ages, Social Security, pensions, spending, survivor spending, healthcare before and after 65, life
  events); "Follow my retirement plan" can be turned off per scenario. Forecasting prompts to set up the plan first.
- Estate reworked to work with no setup: an estate outlook projects the estate from any forecast scenario (as
  planned, this year, or a chosen year) with life insurance in force (term ends, group cover ends at retirement,
  ILIT-owned outside the estate), debts, settlement costs, federal estate tax with portability, heirs' income tax on
  pre-tax accounts and the step-up; a year-by-year chart of what heirs would receive; per-child shares with ages.
  An estate checklist (wills, POAs, directives, guardians, executor, beneficiary designations, term length vs. the
  kids' ages, trusts) and a quick setup that records wills, fills missing beneficiary designations as unverified
  spouse-then-children, and creates death-order scenarios so the detailed attorney model runs with one click
  (`GET estate/outlook`, `POST estate/quick-setup`). See docs/TAX_RULES.md (estate outlook) for sources.
- Snowball account values include uninvested cash and margin (Snowball's position list omits them; its portfolio
  value includes them) as a `CASH` holding. An account's value now follows the source that supplies its positions
  unless another source is chosen for the balance, and another source's newer balance no longer overrides it.
  Verified against Snowball for every linked account on 2026-11-22.
- Planning › Forecasting (modeled on Monarch's Forecasting): setup flow (household, take-home income, accounts,
  paycheck contributions, retirement age); net-worth chart through the end of plan with draggable life-event markers,
  goal annotations, hover readout and double-click to add; stats (net worth end of year, investable at retirement,
  retirement ages, net worth at end, chance of success); Accounts / Cash flow / Events tables; high-level and
  per-account assumptions (growth with glide paths, contributions, withdrawal timing, penalties, tax rates, savings
  splits, withdrawal order); events: retire, Social Security, end of plan, income, expense, windfall, buy a home,
  have a kid, new job, career break, sell a property, college; scenarios (new, duplicate, compare) and seeded Monte
  Carlo chance of success with a fan band.
- Beyond Monarch: seeded from Legacy records (payroll take-home, burn rate, debts with escrow kept as housing cost
  after payoff, Social Security from the earnings record, payroll 401(k) deferrals, family goals); required minimum
  distributions; survivor Social Security and spending; partial first year from today; children's accounts excluded.
- Engine runs in the browser (`resources/js/lib/forecast.ts`) so the chart updates while dragging; planning
  estimates in floats. Scenarios store choices only (`forecast_scenarios`), so balances and pay stay live.
- Forecasting, second pass: 21 event types in seven groups plus presets (inheritance, business sale, bonus,
  wedding, care for a parent, gifts, big trips, charity, kids leave home, move, downsize, part-time work): pension
  (COLA, survivor share), health insurance until Medicare, long-term care, buy a rental (rent, vacancy, management),
  renovation (adds value and basis), buy a car (loan, depreciation, trade-in every N years), pay off a debt,
  spending change, stock vesting and equity exit; windfalls can go straight into an account.
- Home and rental sales now estimate capital-gains tax from the property's basis (purchase, closing costs,
  improvements), with depreciation taken (Legacy's depreciation schedule) recaptured at 25% and the $250k/owner
  exclusion on a primary home; a sale can buy a replacement home and change income and spending afterwards.
- College is tied to a child (starts at 18, tuition growing 5%/yr, aid %), paid from the 529 even when the 529 is
  left out of net worth.
- Wired to Retirement: the seed carries the baseline retirement scenario; a forecast starts from (and re-syncs to)
  its retirement and planning ages, Social Security claiming age and PIA (SSA claiming factors), pensions, spending,
  pre-65 healthcare and life events; Retirement shows the primary forecast.
- Wired to Equity: future RSU tranches become after-tax vesting income that stops at retirement; options, private
  shares and liquidity tranches become a draggable exit; prices from the market, the latest company valuation, the
  last equity event or the grant. The Equity page explains and links this.
- "From your records" suggestions (retirement plan changes, equity, college per child, health insurance before 65).
- Charts: smooth net-worth area with negative shading, stacked by account type view, retirement shading, ages under
  the years, debt payoff flags, overlapping markers stacked into lanes, hover "+" to add an event and a richer
  tooltip; Cash flow tab gains income-vs-spending bars by kind with savings draws shown.
- Implemented and unit-tested (`forecast.test.ts`, `ForecastingTest`); tax rates in Forecasting are flat
  assumptions, not the tax engine.

## Unreleased — dividend imports

### Fixed
- Dividends in accounts whose transactions are owned by Snowball (e.g. the individual brokerage) were never read from
  Monarch for Tax › Dividends & income. Monarch income now feeds the tax view for all linked accounts, cross-connection
  duplicates are skipped, and Snowball's monthly dividend totals fill any remaining gap per taxable account.

## Unreleased — standard vs itemized

### Implemented
- Tax runs compute the return both ways and automatically use the lower-tax deduction (previously a Schedule A total
  vs standard comparison that ignored the 2/37 limit, non-itemizer charity, AMT and NJ). The tax unit can elect
  standard or itemized instead; the run reports the recommendation and what an election costs.
- "Standard or itemized deduction" card on the tax calculation and earnings overview, with the election control.

### Verified
- `test_deduction_choice_compares_full_tax_and_honors_election`.

## Unreleased — retirement planning

### Implemented
- Planning › Retirement overview: when you retire, chance of success, how long money lasts, retirement spending and
  what the plan supports, estate at end of plan; savings chart with Monte Carlo range and income-source chart
  through the end of life, in today's or future dollars; life-event timeline; burn rate; retire-earlier/later table;
  per-person Social Security with claiming-age comparison; year-by-year table; stress tests.
- Six-step setup wizard (people, Social Security, spending, income & windfalls, savings & investing, review) that
  saves the plan and baseline scenario and runs the projection and Monte Carlo.
- Social Security benefit calculated from the SSA earnings record (paste from ssa.gov or W-2s on file), or from a
  statement PIA; stored per person (`ss_profiles`).
- Engine: spousal top-up corrected to (50% of worker PIA − own PIA) with its own reduction; survivor reduction and
  RIB-LIM; earnings test; planning age inclusive; pre-65 healthcare only after retirement; age-dated and repeating
  events in today's dollars; 401(k) contributions default from payroll; salary from payroll when no base salary.
- Spending baseline includes synced transactions awaiting import review and excludes mortgage/loan payments.

### Verified
- PIA hand calculation (average earner born 1965 → $2,718.30), claim/spousal/survivor factors, earnings-test
  withholding, sustainable-spending bisection. Not reconciled to an SSA statement.

## Unreleased — rental depreciation

### Implemented
- Property › Depreciation tab: building basis (with an assessment-based land/building split), depreciable assets
  (SL-MM, SL, MACRS 200DB/150DB with bonus and §179, or a fixed amount carried from a prior return), this year's
  amount, accumulated and remaining basis per component, and a year-by-year schedule.
- Schedule E depreciation now comes from these components (previously building-only straight line); rental cards
  on Business income show depreciation and net after depreciation.

### Verified
- Pub. 946 Table A-1 rates and mid-month first-year fractions against hand calculations in `RentalDepreciationTest`.
  Not yet reconciled to a CPA asset list.

## Unreleased — accounts portfolio view, investments analytics, dividend & other income

### Implemented
- Accounts: grouped portfolio-style table (cash, investments, retirement, education, cards, loans) with balance,
  change over 1D/1M/3M/YTD/1Y, return and a 1-year sparkline; net-worth/assets/liabilities trend.
- Balance history: Monarch net-worth history by account backfills a year (weekly) and extends weekly; Snowball
  period start values fill dated balances for accounts only Snowball reports.
- Investments: daily Snowball analytics per account (total/period returns, dividends received and 12-month
  forecast, yield, day change); positions show day change, gain/loss, yield and forward dividends; instrument
  prices now refresh on every sync (previously only set when first seen).
- Retirement/college accounts typed as generic brokerage are recognised by name (IRA, Roth, 401k, 529,
  "Retirement"); Snowball composite portfolios are skipped.
- Tax › Dividends & income: dividends, interest and other income from Monarch/Snowball transactions in taxable
  accounts, editable like deductions; feed the forecast until a 1099-DIV / 1099-INT is approved.

### Not verified
- Qualified-dividend share defaults to last year's 1099-DIVs (or 0%) until set; transaction categories are
  the aggregator's.

## Unreleased — mortgage payments from the PMS

### Implemented
- Beach-house PMS rows in a Mortgage/Loan category are filed as `loan_payment`, not rental expenses: a
  mortgage payment is principal + interest + escrow, and the interest (from the debt) and escrowed taxes
  (from the property) already reach Schedule E. Previously such rows marked "expense" were deducted in full.

## Unreleased — vehicle registration deductions

### Implemented
- New deduction type "Vehicle registration" (Schedule A line 5c, personal property tax, within the SALT cap),
  matched by default to categories like "Car Registration"; its included total feeds the forecast's
  personal property tax unless a tax input is entered.

### Not verified
- Only the value-based part of a fee is deductible; NJ fees are not value-based, so items need review.

## Unreleased — insurance ↔ property/asset linking

### Implemented
- Real estate and asset pages have an Insurance tab listing the policies that cover the item (with its limits,
  deductibles and premiums) and linking it to another policy; policy cards on Insurance › Policies show
  "Covers:" with add/remove. Links are coverage lines; with no line chosen a "Covered item" line records it.

## Unreleased — debt detail and amortization-based interest

### Implemented
- Debts › each debt opens a detail view: balance history rebuilt from today's balance and projected to payoff,
  interest vs. principal by year, the current payment's calculation, monthly and yearly schedule tables, an
  extra-principal what-if, interest by year with its basis, Form 1098 reconciliation, payments and loan terms.
- Debt interest for the tax forecast and the Debts card now follows the amortization schedule instead of
  today's balance × rate (which understated interest on amortizing loans, e.g. a 2.5% mortgage by ~5%).
  A closed year without a 1098 is estimated from the schedule instead of being missing.

### Verified
- Against a 2025 Form 1098: schedule interest within $1.01 of the reported amount for a fully amortizing loan.

## Unreleased — municipal tax portal collector

### Implemented
- Properties can link the town's Edmunds GovTech WIPP "View taxes" page. A daily 06:00 ET task (and "Refresh now")
  reads the public tax account: quarterly bills become installments, quarters shown as paid become paid installments
  with a property-tax expense dated when the payment posted (payments are matched to quarters by amount and expected
  late interest), assessments and the latest full-year levy are updated, and past-due quarters raise a daily alert.
- Outbound host: `api.edmundsgovtech.cloud` (public data, identified user agent, once a day per property).

### Not verified
- Payment-to-quarter matching is heuristic when one payment covers several quarters; quarters older than the
  portal's payment history use the due date.

## Unreleased — deductible spending from Monarch

### Implemented
- Aggregator syncs keep every transaction whose category is tax-relevant (medical, charity, child care, education,
  NJ 529, property tax, income tax payments) as a deductible item, reading back to January of last year on the
  first pass. Other categories are only listed so they can be mapped. Default category matches can be overridden.
- Tax › Deductions: totals per type with payee line items and their transactions; exclude, include or move an item
  (kept across re-syncs); choose which categories count.
- Medical (Schedule A line 1), cash charity (line 11) and NJ 529 totals feed the forecast unless an amount is entered
  on the tax unit. Net refunds never create a deduction.

### Not verified
- Category totals are not reconciled to receipts, HSA/FSA reimbursements or charity acknowledgments.

## Unreleased — prior-year returns and forms

### Implemented
- Tax forms entered by hand can be approved (`POST /tax/documents/{id}/approve`, Forms tab); key boxes are required.
- An approved Form 1098 that names a debt (`boxes.liability_id`) is that year's actual mortgage interest.
- A return as filed is recorded as tax input `filed_return` (one per jurisdiction). It supplies next year's prior-year
  tax and AGI for safe harbor, and shows as "Filed" in Earnings › Overview history.
- Rates (`r` fields, e.g. debt interest rate) are typed and shown as percentages and stored as decimals; values above
  1 are rejected. Existing rates typed as percentages are converted.

## Unreleased — debt interest year to date

### Implemented
- Debts carry "interest paid this year" with an as-of date (from a statement). Debts › Interest paid shows year-to-date,
  projected full-year interest and where it lands (Schedule A or Schedule E), with inline updating.
- One calculation (`DebtInterest`) feeds both that card and the tax forecast.

### Fixed
- Rental mortgage interest was computed but not added to Schedule E expenses.
- A qualified-residence loan secured by a rental or second home is no longer also deducted on Schedule A; second-home
  property tax reaches Schedule A only through the rental worksheet's personal-use share.

## Unreleased — insurance schedule

### Implemented
- Coverage lines carry their own premium, a line kind (coverage, deductible, fee, tax, credit) and text limits
  ("Included", "Yes"). Policies add an extendable term end, employer-sponsored flag and notes; premium history per year.
- New policy kinds `permanent_life` and `group_life`; asset kind `trailer`. Life totals, estate inputs and net worth
  (cash value) include them.
- Insurance › Policies shows each policy as a card with coverage grouped by insured property/asset (linked), fees and
  credits apart, premium history and year-over-year change; life policies in one table with cost per $1,000.
- Analysis: flood and homeowners lines on one house are no longer reported as overlaps; an umbrella coverage line
  counts as umbrella coverage for rentals.
- `php artisan legacy:insurance-import` loads a normalized schedule as a member (grants and audit apply), links
  properties by address, people by name, assets by VIN/hull number, creates missing vehicles/boats, and is re-runnable.

## Unreleased — Earnings overview

### Implemented
- Earnings › Overview (`GET /earnings/overview`): income by source from the latest tax run with drill-down, income →
  taxes → after-tax waterfall, paid-to-date vs year-end vs tax for federal and NJ, estimated payments, monthly actuals
  with a payroll-only projection to year end, year-over-year AGI and tax, and the run's missing inputs and assumptions.
  Flags the forecast as out of date when paychecks, books or tax forms change after it ran. Every chart has a table.

## Unreleased — tax forecast inputs

### Implemented
- Payroll projection without a W-2: YTD plus remaining regular paychecks, bonus/RSU not repeated; W-2 boxes derived
  from gross less pre-tax deductions when the stub has no taxable-wage YTD lines.
- Current-year property tax: unpaid installments, else the public-record annual tax (labeled assumption). Also used
  for Schedule E rentals.
- Mortgage interest estimate (balance × rate) when no payments are recorded; missing-rate note otherwise. Mortgage
  principal outstanding defaults from balances. Aggregator loan rates/payments fill blank debt fields.
- McNutt Finance filing type sets an unclassified LLC's tax classification so its books reach Schedule C.

### Not verified
- Estimates are not reconciled to Form 1098 or tax bills; replace with actuals when they arrive.

## Unreleased — paystub lines

### Implemented
- Paystub fields `additional_medicare` (0.9% surtax), `post_tax_deductions` and `net_adjustments` (after-tax
  reimbursements). The net-pay check counts them; projected W-2 Medicare withholding (box 6) is Medicare + Additional
  Medicare. The "YTD less than current" check no longer applies to net adjustments.

## Unreleased — combined accounts with several sources

### Implemented
- An account linked to several sources (e.g. Monarch and Snowball) takes each kind of data — balance, holdings,
  transactions — from one source. Default: the primary source supplies what it reports and another linked source fills in
  holdings or transactions the primary lacks; each can be chosen explicitly on the account's Sources tab.
- Same-day positions from a different source than the balance no longer override the reported balance in net worth.
- "Combine another account into this one" on the account's Sources & duplicates tab links any two accounts manually.

## Unreleased — paystub values from assistants

### Implemented
- MCP tool `submit_paystub_values`: an assistant that can read the paystub (e.g. Claude) submits pay date, period and
  current/YTD amounts; Legacy runs the payroll checks and creates a review draft. Optional paper copy as base64, via a
  24-hour link, or attached on the new draft page (`extractions/{id}`). Approval still happens only in the app.

## Unreleased — hide, ignore and de-duplicate accounts

### Implemented
- Accounts can be **hidden** (still synced, left out of net worth, investments, planning, estate, tax strategies, MCP and
  the default accounts list) or **ignored** (additionally, no source writes balances, holdings or transactions to it and
  sync never re-creates it). Reason recorded and audited; restore at any time.
- Duplicate finder (Accounts › Find duplicates, and per account under Sources & duplicates): scores existing account
  pairs on mask, institution, name, type and balance; merge either way, mark "not duplicates" (remembered), or — when one
  source reports both, e.g. an aggregate — ignore one.

## Unreleased — schedules

### Fixed
- Approved connections never synced on their own: a preview reset the scheduler clock, REST connections were excluded
  and connections in `error` were never retried. Scheduling now uses `next_sync_at`; approval queues the first sync;
  failures retry after an hour. The scheduler checks every 15 minutes (was hourly).

### Implemented
- Admin › Schedules: every data-source sync (interval, next run, last success, Run now), on-demand county-record pulls,
  system cron tasks with heartbeats, and run history with full output (parameters, timing, attempts, result, error,
  metrics). Runs are visible to members who can read the connection or property.

## Unreleased — side-business and rental ingest

### Implemented
- Integrations: **Beach House PMS** (Family Office API, `fo_` key) feeds one property's stays and expenses;
  **McNutt Finance** (Data API, `fin_` key, one per business) feeds a business entity's cash-basis books
  (`business_ledger_lines`). Both follow key → Test → Preview → Approve → Sync, run as `integration.sync` jobs and
  reconcile against the provider's own P&L.
- PMS sync upserts by `external_id`, keeps a person's reclassification (family/donated stays, expense category and
  treatment), archives rows deleted in the PMS, records kept damage deposits (`damage_recovery`) and links expenses the
  PMS imported from Monarch to the Monarch transaction.
- Finance sync creates the business entity from the Finance profile when none is chosen, suggests a Schedule C line per
  account (editable), and stores the Finance tax estimate as provisional.
- Tax inputs: Schedule C uses connected books when present for the year (meals 50%, draws and income tax excluded);
  Schedule E rents include kept damage deposits. Sources in `docs/TAX_RULES.md`.
- New page Earnings › Businesses & rentals.

### Verified
- `BusinessAndRentalSourcesTest` with fictional fixtures (idempotent re-sync, user edits kept, deletions, Schedule C and
  Schedule E inputs). Not yet verified against the live PMS/Finance APIs. Runner rules unchanged.

### Not implemented
- Finance accrual journals, invoices, payments and expenses datasets (cash events are sufficient for a cash-basis
  Schedule C); `deletions` (cash events are append-only).

## Unreleased — Monmouth County records

### Implemented
- "Pull county records" (job `property.county_records`): reads the Monmouth tax-board record card (full tax-list history
  of land/improvement/total assessments, last/this-year taxes, SR1A sales with book/page, price, NU code, grantee) and
  looks up each deed/mortgage book & page in the County Clerk OPRS index (instrument number, recording date, parties,
  document type). Manual entries are never overwritten; re-running enriches in place.
- Owner decision: the tax-board host's robots.txt (`Disallow: /`) is not honored. Requests are on demand, one property at a
  time, identified by user agent, and paced.

### Verified
- Parsers checked live against one real card and OPRS book/page search; `CountyRecordsTest` uses fictional fixtures.

### Not implemented
- OPRS document images: the viewer step redirects automated sessions to an error page; images are still attached
  manually. OPRS name and block/lot searches currently fail on the county side (empty municipality/type lists).
- Ocean County: the clerk search is a Windows desktop application; no web interface to read.

## Unreleased — property value estimates

### Implemented
- "Estimate from nearby sales": deterministic comparable-sales indication from the NJ tax list (usable sales within 1.6 km
  in 3 years, median sale ÷ current assessment × subject assessment, quartile range), saved as a proposed valuation.
- "Record an estimate": enter a Zillow/Redfin/Realtor.com/appraisal/broker/own figure with range, date and link; accept
  immediately or keep as a proposal.

### Not implemented (by design)
- Scraping Zillow/Redfin/Realtor.com: their terms prohibit automated collection and they block it. Licensed feeds
  (RentCast key, Zillow via Bridge) remain supported.

## Unreleased — property tax records, recorded documents, joint title

### Implemented
- Property taxes: assessment and levy history per year from the NJ tax list (MOD-IV), NJ quarterly installments
  (projected from last year until the bill is entered), "Record payment" posts a `property_tax` expense used by the tax
  engine, due-date alerts. Deep link to the Monmouth property record card (tax list history) and the Ocean tax board.
- Recorded documents per property (deed, mortgage, satisfaction, lien, easement…) with book/page/instrument number,
  optional link to the secured loan, and "Attach PDF" into the Vault. The deed reference is pre-filled from the tax list.
- Owners editor for properties, assets, accounts and debts: sole, joint tenancy with survivorship, tenancy by the
  entirety (spouses, real property only), tenants in common (any shares), community, trust, entity. Effective-dated;
  prior title is end-dated, not deleted.

### Not implemented (by design)
- Automatic download from the county clerk systems: Ocean County's search is a Windows ClickOnce application with a
  proprietary service and click-through terms, Monmouth OPRS did not respond to automated requests, and the county
  tax-board site disallows automated access (robots.txt). Users download images there and attach them.

## Unreleased — live Monarch and Snowball integrations

### Implemented
- Wealth → Integrations: multiple connections per provider, each with its own scope, credentials, tool mapping and schedule.
  Monarch via its official MCP server (OAuth 2.1, PKCE, dynamic registration, read-only); Snowball Analytics via its MCP
  server and a personal key. Per-provider instructions for what to do in the third-party app.
- Test (tools/list) → preview (dry run, no writes) → approve → sync (`integration.sync` job, hourly scheduler).
- Cross-source de-dupe: accounts are matched by external id, mask, institution, name, type and balance; confident matches
  link to the existing account, ambiguous ones are created and flagged as possible duplicates with a merge action.
  One authoritative source per account writes balances/holdings/transactions; other sources are compared and
  disagreements (balance, holding quantity, missing position) become source conflicts that can be ignored or resolved by
  trusting a source.
- Provenance: accounts, holdings, balances, transactions and lots carry `_sources`; tables and account pages show
  source icons (authoritative outlined). Account → Sources tab shows what each source last reported.
- Synced transactions are staged as import batches, so review/commit/reverse and fingerprint/enrich de-dupe apply.

### Verified
- `IntegrationsTest` (4 tests) against faked Monarch/Snowball MCP servers (JSON and SSE responses).

### Not verified
- Real tool names and payload shapes for both providers: discovered on Test and shown for approval before any write;
  field parsing is schema-tolerant but untested against live accounts.

## Unreleased — property records and secured loans

### Implemented
- Add-by-address property lookup: US Census address validation, NJ MOD-IV parcel match (block, lot, qualifier, PAMS PIN,
  class, assessed values, last-year tax, deed book/page/date, last sale, year built), ranked candidates, or search by
  municipal code + block + lot. Links to Zillow, Realtor.com, NJ tax-assessment search and the Monmouth (OPRS) /
  Ocean County clerk record searches.
- Applying records stores block/lot and parcel facts on the property, adds an accepted tax-assessment valuation and
  optional licensed AVMs (RentCast, Zillow via Bridge) as *proposed* valuations; lookup history is kept.
- Valuation review (accept/reject proposed valuations).
- Loans linked to homes, vehicles and boats (`collateral_type`/`collateral_id`) with a financing view: value, secured
  debt, equity and loan-to-value. New asset detail page; vehicle make/model/year/registration fields.

### Verified
- `PropertyRecordsTest` (5 tests, faked providers). Live lookup against Census + NJOGIS after deploy.

### Not verified
- Bridge (Zillow) response parsing — no agreement/token available. RentCast parsing verified only against its docs.

## 1.0.0 — initial platform (unreleased)

### Implemented
- Laravel 12 API + React 19 SPA: home, net worth, accounts, investments, real estate, assets, debts, imports, year close,
  payroll, equity, tax (units, runs with trace, what-if, strategies, estimated payments, rule packs), planning (scenarios,
  projections, Monte Carlo, stress, comparisons, spending baseline), estate, insurance, family & entities, governance,
  vault, reports & sharing, access, settings, activity, notifications, search, all-records browser.
- Deny-by-default access model (scopes × domains × actions × years, expiry, steward approval), TOTP step-up.
- Python calculators: federal + NJ tax (2025, 2026 packs), rental classification, strategies, planning engine,
  debt, estate, equity, imports, document text extraction.
- Encrypted vault, leased compute jobs, transactional outbox, notifications, hash-chained audit.
- MCP connector with OAuth 2.1 (DCR, PKCE, rotating refresh).
- Release-based deployment for the shared host (preflight, install, rollback, status, backup, restore drill).

### Verified
- 30 PHP feature/unit tests, runner pytest suite, 8 Vitest tests, strict TypeScript, MySQL DDL static check,
  read-only production preflight (0 problems). See [docs/ACCEPTANCE.md](docs/ACCEPTANCE.md).

### Not verified yet
- Tax rule packs await named professional approval (all runs are "estimate" until then).
- First deployment, TLS issuance, SSO registration, notification token, backup/restore on the host.
