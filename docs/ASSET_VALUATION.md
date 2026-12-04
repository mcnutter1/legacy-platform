# Asset valuation engine

What an asset (car, boat, ring, handbag, painting, furniture…) is worth today and where its value is heading. Planning
estimates for net worth, forecasting and the estate outlook — **not** appraisals for insurance, tax or sale.

## Today's value (in order)

1. The latest **accepted market valuation**: an appraisal, comparable sales, your own value, or an AI estimate.
2. Otherwise the **baseline curve** for the kind, from what was paid and when (`AssetCurves::baseline`).
3. Otherwise the **cost**. Net worth keeps using cost when there is no valuation (unchanged); the baseline is used for
   the asset page, the forecast and the estate projection.

An AI estimate never displaces a recent appraisal or owner value: if an accepted non-AI valuation from the last 365 days
exists, the estimate is stored as *proposed* and shown with a "Use it" button.

## Expected yearly change (in order)

1. Set by the owner (Asset › Value › Change rate), kept until cleared.
2. From the latest AI estimate (`annual_rate`, over the next five years).
3. The kind's default below.

A forecast scenario can still override any asset's rate (Forecasting › property settings).

## Baseline curves (`App\Services\Valuation\AssetCurves`)

Rules of thumb, deliberately simple. *Implemented*, not verified against market data.

| Kind | First year | Then per year | Floor (share of cost) | Basis |
| --- | --- | --- | --- | --- |
| Vehicle | −20% | −15% | 10% | Commonly cited new-car depreciation (about 20% in year one, ~15%/yr after; e.g. Edmunds, Kelley Blue Book guidance) |
| Boat | −15% | −8% | 15% | Marine dealer/broker rules of thumb (≈15% year one, 6–10%/yr after) |
| Trailer | −10% | −7% | 15% | Utility/boat trailer resale rule of thumb |
| Aircraft | −10% | −5% | 25% | Light general-aviation resale; well-maintained aircraft hold value |
| Jewelry | −30% | +2% | — | Retail markup lost on purchase; long-run roughly tracks metal/stone prices |
| Handbag | −20% | +3% | — | Most designer bags resell below retail; top houses (Hermès, Chanel) have appreciated — the AI rate should capture brand |
| Art | — | +4% | — | Broad art-market averages; varies enormously by artist |
| Wine | — | +5% | — | Fine-wine index averages; everyday wine does not appreciate |
| Collectible | — | +3% | — | Established categories; varies widely |
| Musical instrument | −15% | 0% | 40% | New instruments lose ~15% then hold; fine vintage instruments appreciate |
| Furnishings | — | −10% | 10% | Furniture resale |
| Electronics | — | −25% | 5% | Consumer electronics obsolescence |
| Clothing | −50% | −20% | 5% | Secondhand clothing resale |
| Sporting goods | — | −15% | 10% | Resale rule of thumb |
| Tools | — | −10% | 15% | Resale rule of thumb |
| Other | — | 0% | — | No default; set a rate or get an estimate |

Business interests, private funds, digital assets, intellectual property and receivables are not valued by the engine
(they need statements, marks or appraisals) and keep their existing valuations.

Projections (`AssetCurves::project`, the asset's value chart, the forecast) compound the rate yearly using floats and
stop depreciation at the floor.

## AI estimates (AWS Bedrock)

- **Off by default.** `ASSET_AI_VALUATION_ENABLED=true` turns it on; `ASSET_AI_VALUATION_MODEL` (default Claude Sonnet
  5.5 via the US cross-region inference profile `us.anthropic.claude-sonnet-5-5`), `ASSET_AI_VALUATION_REGION`, `ASSET_AI_VALUATION_REFRESH_DAYS` (30).
  Credentials come from the server's instance role (`bedrock:InvokeModel` on that inference profile); no keys.
- **Runs only in the `asset.revalue` job** (bulk queue): from the asset's Re-value button, and daily
  (`legacy:tick asset_values`, 06:20) for assets not valued in the last 30 days, running as the member who added them
  (their access re-checked when the job runs).
- **What is sent** (`AssetValuationService::facts`): the kind, make/brand, model, year, materials, dimensions, condition,
  quantity, color, odometer/engine hours/length, purchase price and purchase month. **Never** the asset's name,
  description, serial number/VIN/HIN, plate, registration, location, stored-at home, owners or any other record.
- **What comes back** is forced into a tool schema and validated (`BedrockValuer::validate`): value, low ≤ value ≤ high ≤
  5× value, yearly rate between −60% and +50%, confidence 0–1, a short rationale (HTML stripped, sealed at rest).
  Anything else is rejected and retried next day; "can't value" asks the owner for more detail instead of guessing.
- **Stored** as an accepted market valuation (method `model`, source `bedrock:<model>`, with range and confidence) —
  the owner chose auto-accept — so it flows into net worth, the estate and the home's contents estimate like any other
  valuation. Re-running the same day replaces that day's estimate.
- **Limits:** the model has no live listings or auction feeds; estimates reflect its training knowledge. Fast-moving
  markets (collector cars, top handbags) can be off; an appraisal always wins.

## Vehicle and boat specifics (`AssetSpecsService`)

The asset page's **Specs & options** card (vehicles and boats) records what a pricing guide asks for, stored in
`assets.specs` (keys per kind in `Taxonomy::ASSET_SPECS`): trim, body style, drivetrain, engine, transmission, fuel,
colors, title and accident history, owners (vehicles); boat type, hull material, beam, propulsion, engines and
horsepower, trailer, freshwater use, storage (boats); plus a list of options & packages. Make, model, year, odometer,
length and engine hours are edited alongside. Saved with `If-Match`; unknown keys are dropped and pick-lists enforced.

- **Decode VIN** (vehicles): `POST assets/{id}/decode-vin` sends only the 17-character VIN to NHTSA's free vPIC service
  (`vpic.nhtsa.dot.gov`), on request, rate-limited to 20 a minute per person, and only for people who may see the VIN. It
  returns a *proposal* (make, model, year, trim/series, body, drivetrain, engine/motor, transmission, fuel, doors, seats,
  wheels and standard equipment); nothing is saved until the owner chooses "Use these details".
- **HIN** (boats) is decoded locally (33 CFR 181.25): manufacturer code, model year and build month; a mismatch with the
  recorded year is pointed out.
- **Find trims & options** queues `asset.catalog` (interactive queue): Claude on Bedrock lists the trims (with MSRP when
  known) and grouped option packages offered for the make/model/year, sending only kind, make, model, year and trim.
  Stored in `assets.specs_catalog` as suggestions to pick from; there is no free trim/option database (KBB, Edmunds and
  J.D. Power data is licensed), so lists should be checked against the window sticker or build sheet.
- **Valuation:** the specs (labelled) are added to what the valuer sees, so trim, drivetrain and options inform the AI
  estimate. The VIN/HIN itself is never sent to the valuer.

## Value & loans tab (homes and assets)

The first tab on every property and asset (`GET value-equity/{property|asset}/{id}`, `ValueEquityService`) replaces the
former Loans & equity and Valuations tabs (old `?tab=financing|valuations` links land on it):

- **Equity over time** — a stacked chart of equity (green) on top of what is owed (rust) with total value as the line,
  LTV labels, and a dashed projection for 5/10/20 years; a table alternative lists value, owed, equity and LTV by year.
  Past years interpolate between the purchase price, accepted market valuations and today's value; future years grow
  today's value at the yearly rate (assets stop at their floor). Each secured loan's balance comes from its payment
  schedule (`DebtSchedule`): history back to origination, projection to payoff; a loan whose payment does not cover
  interest carries its balance forward. Floats; planning view.
- **Rail** — value today with range, owed, equity and LTV; the AI estimate (assets) with Re-value; the expected yearly
  change (assets as above; homes default to 3%, owner-set via `PUT properties/{id}/value-rate`, ±30%, and fed to the
  forecast as that property's growth); each loan with rate, payment, paid-down share and payoff.
- Below the chart: the secured loans (link or add) and the valuation tools and history (record an estimate, comparable
  sales for homes, accept/reject proposals).

## Where values flow

- **Assets:** each asset's Value card (today, range, why, yearly change, history and a 5/10/20-year projection).
- **Net worth:** accepted valuations (including AI estimates).
- **Forecasting:** every owned asset of a kind above joins the forecast — vehicles, boats, trailers and aircraft as
  *Vehicles*, the rest as *Personal property* — at its own rate. Like vehicles before, they are off in a scenario's
  totals until included, but always count in the Net worth page's projection and the estate outlook.
- **Estate:** today's estate already counted assets; projected years now include all of them, valued by the forecast.
- **Insurance:** the home contents estimate prefers replacement/insurance appraisals, then market value (which may be an
  AI estimate).

## Insurance value vs. market value

Valuations carry a purpose. `market` (fair market value) drives net worth, the value chart and the AI trend.
`replacement` (the cost to replace new) and `insurance` (an insurer-facing appraisal or agreed value) are the
**insurance value**. They are never counted in net worth. Insurance values are used for:

- Home contents compared with the policy's personal property limit (`HomeContents`: replacement → insurance → market).
- The unscheduled jewelry and watch theft cap, and the insurer package report.
- The coverage matrix's Valuables row: the replacement value compared with the scheduled limit. Only a valuation whose
  method is `appraisal` counts as an appraisal; anything else is shown as an estimate and still prompts for a
  certified appraisal before scheduling.
- The Value tab's Insurance value block (`ValueEquityService::profile()['insurance']`).
