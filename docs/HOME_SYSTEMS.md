# Home systems & fixtures (home inventory)

The mechanical systems, appliances and fixtures in a home — furnace, water heater, wall oven, roof, generator, pool
heater — tracked under the property they belong to, with where each came from, how long it should last, its warranties,
its service history and what it would cost to replace.

## Records

| Record | What it holds |
| --- | --- |
| `home_systems` (property › Systems & fixtures) | kind (taxonomy), name, location, make/model/serial, capacity, fuel, origin (came with the home · improvement · replacement · purchase), install date (exact or estimated), the improvement it came from, the unit it replaced, installer, purchase cost, quality tier, expected life / service interval overrides, homeowners coverage class, replacement cost with method, as-of date and sources, condition, status (in service · needs repair · replaced · removed) |
| `home_system_warranties` | manufacturer / installer / extended / home-warranty / service-plan cover: parts, labor or both, what it covers, provider, start and end (empty end = lifetime), registration, claim contact, cost, transferable, the warranty document |
| `home_system_services` | each visit: date, maintenance / repair / inspection / replacement / recall / installation, what was done, parts, provider, total cost, who paid (out of pocket, warranty, home warranty, insurance, split, no charge), the amount the family paid, the warranty claimed, next due date, invoice, and the property expense it was booked as |

Documents attach to a system (`document_links` subject `home_system`) and also appear under its property. Emailed
attachments can be filed straight to a system from Imports › Email. A system linked to an improvement must be on the
same property; a new system with `replaces_id` retires the old one (status *replaced*, removed on the new install date);
a repair or replacement logged on a system that needs repair puts it back in service.

## Taxonomy (`Taxonomy::HOME_SYSTEM_CATALOG`)

87 kinds in 11 categories (heating & cooling, water & plumbing, electrical & power, kitchen, laundry, roof &
exterior, interior finishes, pool & outdoor, safety & security, smart home & tech, other). Each kind carries:

- **Typical life** (low–high years), from the InterNACHI *Standard Estimated Life Expectancy Chart for Homes* and the
  NAHB/Bank of America *Study of Life Expectancy of Home Components*. Expected life is the midpoint unless the record
  overrides it; end of life = install date + expected life.
- **Routine service** and interval (e.g. furnace tune-up every 12 months, dryer vent cleaning, generator annual service,
  septic pumping every 36 months).
- **Coverage class**: built-in systems are part of the dwelling (Coverage A), detached structures and pool equipment
  other structures (B), freestanding appliances personal property (C). A record can override it (e.g. a built-in
  panel-ready refrigerator).
- **Replacement-cost band**: national rule-of-thumb installed prices for standard, premium and luxury tiers, priced in
  `HOME_SYSTEM_PRICE_YEAR` (2025). These are planning figures, not quotes.
- The capacity label (BTU/h, gallons, kW, tons…) and whether a fuel applies, which the form uses to show those fields.

Every home is expected to have heating, a water heater, an electrical panel, a roof, smoke and CO detectors, a
refrigerator, an oven or range, a dishwasher, a washer and a dryer; missing ones show as one-click *Not yet recorded*
buttons on the tab (never as action items).

## Replacement cost and actual cash value

`HomeSystemService` uses, in order:

1. the record's own `replacement_cost` — a quote, receipt, appraisal, owner figure, or an **AI-researched** price
   (`replacement_cost_method: ai_research`, with the sources and the like-kind model priced in `replacement_cost_note`);
2. otherwise, when the purchase cost and install date are known, the **price paid indexed** forward at 3% a year
   (`indexed_purchase`) — the best guide for custom or one-off work such as a wine cellar, deck or pool;
3. otherwise the **catalog estimate**: the kind's band for its quality tier, indexed forward from the price year at 3% a
   year, rounded to $10, with a −20% / +25% range. It is labelled *catalog estimate* everywhere it appears.

Actual cash value = replacement cost × max(10%, 1 − age ÷ expected life). Both are planning estimates (floats are
used for the index and depreciation ratio); they are not ledger or tax values and are not used for net worth.

**Why an assistant, not a built-in model call.** Pricing a like-kind replacement needs current retailer and installer
prices, which change monthly and vary by region. The connected assistant (Claude via MCP) can research them with
sources the family can check, and its figures arrive as one-click proposals through `propose_record_change`. This adds
no new outbound egress from the server. The `estimate_replacement_costs` prompt runs it; the catalog estimate is the
always-available fallback. A server-side model call (as document extraction does) can be added later behind a flag
once that egress is reviewed.

## Insurance

The tab totals in-service systems' replacement cost and actual cash value by coverage class and sets them against the
active homeowners limits on file for the home (dwelling, other structures, personal property, and whether equipment
breakdown is endorsed). The coverage matrix adds:

- **high** — the personal-property limit is below the replacement cost of the inventoried appliances plus the
  belongings stored at the home;
- **medium** — those use more than half the limit (anything not yet recorded still counts against it);
- **high / medium** — the other-structures (Coverage B) limit is below, or more than 75% used by, the recorded detached
  structures and yard equipment (fence, patio, pool, hot tub, pergola);
- **low** — no equipment breakdown endorsement while the inventory holds $50,000 or more of systems and appliances.

### Belongings stored at a home (`HomeContents`)

Assets have a **Stored at** property (plus a free-text spot such as a room, safe or storage unit). Owned assets of the
personal-property kinds (`Taxonomy::PERSONAL_PROPERTY_ASSETS`: jewelry, art, collectibles, wine, handbags, furniture &
furnishings, electronics, clothing, sporting goods, tools, musical instruments, other) stored at a home count toward
its personal property (Coverage C) estimate, next to the freestanding appliances, and are listed on the Systems &
fixtures tab under "Belongings stored here".

- **Value used** (an estimate of what replacing the item would cost): the latest accepted replacement appraisal, then an
  insurance appraisal, then market value, then the asset's cost (the whole record — all bottles, the full set). Items
  with none of these are counted as "not valued".
- **Scheduled items count too.** Items scheduled on a valuables floater are included in the total (owner decision) and
  marked "Scheduled", so the total is the full value kept in the home.
- **Vehicles, boats, trailers and aircraft** record where they are garaged or docked but never count: they are insured
  on their own auto, boat or aviation policies.
- Only assets and homes the viewer can see are counted.

## Action items (`ActionItemService` → `HomeSystemService::actionItems`)

| Kind | When | Quick action |
| --- | --- | --- |
| `system_repair` | status *needs repair* (urgency now; names the warranty provider if covered) | Log the repair |
| `system_service` | next service within 60 days or overdue: the last visit's *next due* date, else last visit + interval | Log the service |
| `system_warranty` | a warranty ends within 60 days | Open the system |
| `system_end_of_life` | expected end of life within 12 months or past (urgency soon), with the replacement estimate | Open the system |
| `system_info` | one per home: systems without an install date, or with a service schedule but no visit on record | Open the tab |

Due-now items are emailed by `AlertService` like every other action item.

## Assistant workflows

- `get_home_systems` (read): the whole inventory for a home, or a summary of every home.
- `home_inventory` prompt: read improvement invoices, manuals, warranties and emailed documents and propose the systems,
  their warranties and past service visits, each with its source document attached.
- `estimate_replacement_costs` prompt: research like-kind installed prices and propose them with sources.
- `describe_record_types` / `propose_record_change` cover all three record types; serial numbers are never returned.

## Built in vs. freestanding

Appliances sold both ways (`Taxonomy::HOME_SYSTEM_INSTALLABLE`) have an `installation` field. `built_in` (cabinetry,
panel-ready, slide-in, hard-wired) sets the coverage class to `dwelling`, and `freestanding` sets `personal_property`.
A coverage class set in the same change wins, and setting the class alone updates the installation to match. Other
kinds keep their catalog class: furnaces and water heaters are always dwelling, and electronics are always personal
property.
