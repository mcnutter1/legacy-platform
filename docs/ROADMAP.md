# McNutt Legacy — Product Roadmap

> A family office in software: one trusted place that knows everything the family owns, owes, earns and is obligated to,
> tells you what changed and what needs you, and helps you decide — without ever guessing quietly.

This roadmap is organised by **themes**, each with a thesis, where we are today, and the bets that move it forward.
Horizons are **Now / Next / Later** (sequence, not dates). Every bet must respect the platform's non-negotiables in
[AGENTS.md](../AGENTS.md): authorization at the service boundary, decimal money, determinism with provenance,
"unsupported means unsupported", and no real family data outside production.

---

## Where we are

The foundation is unusually strong for a personal system:

- **A complete balance sheet** — accounts, holdings, real estate, assets, debts, insurance cash value, equity
  compensation — with ownership, title, valuations and history, counted once.
- **A real tax engine** — versioned, hashed rule packs; estimate vs. reviewed runs; filed returns as history;
  carryforwards; rental and business schedules.
- **Records with evidence** — an encrypted Vault with scanning, thumbnails, extraction and links to any record.
- **Obligations as a system** — renewals, expirations, filings, payments and decisions surface as action items and email.
- **Connected sources** — Monarch, Snowball, rental PMS, invoicing, payroll extraction, county records, market data.
- **A daily heads-up** — Home shows how things moved, why, what's coming and what needs you.

What's missing is the next layer: **the system should think ahead, explain itself, and coordinate the people around the
family** — not just record what happened.

---

## Theme 1 — From dashboard to chief of staff

**Thesis:** the highest-value thing we can do is reduce what the family has to *remember* and *notice*. Every number
should come with "so what" and "what now".

| Horizon | Bet | Why it matters |
| --- | --- | --- |
| Now | **Explain-a-change** on every headline number: click net worth / tax position / liquidity and see the attribution (market, contributions, debt paydown, revaluations, new records) for the period. | Trust comes from being able to answer "why did this move?" in one click. |
| Now | **Weekly digest email** built from the Home model (moves, upcoming, due, stale data), opt-in per member, respecting their grants. | Meets people where they are; Home already has the content. |
| Next | **Anomaly detection with thresholds you set**: unusual spend, a missing paycheck, a bill that didn't arrive, a balance that stopped syncing, an expected vest that didn't post. Each becomes an action item with evidence. | Turns passive data into protection. |
| Next | **"Ask the office"** — natural-language questions answered *only* from the user's authorized data via the MCP facade, with citations to records and documents. Read-only; never executes. | The data is already structured and permissioned; this makes it conversational without new risk. |
| Later | **Proactive playbooks**: life events (new child, job change, home purchase, death in the family) generate a checklist across domains — beneficiaries, insurance, withholding, estate documents, titling. | The real job of a family office is orchestration across silos. |

---

## Theme 2 — Planning that stays true

**Thesis:** plans decay the moment they're made. The platform should keep forecasts continuously reconciled to actuals
and show the gap.

| Horizon | Bet | Why it matters |
| --- | --- | --- |
| Now | **Plan vs. actual**: overlay actual net worth, savings and spending on the active forecast scenario; flag drift beyond tolerance. | Converts forecasting from a one-time exercise into a feedback loop. |
| Now | **Tax projection timeline**: chart how the year's projected balance due has moved forecast-to-forecast, with the inputs that changed. | We already store every run; this exposes the story. |
| Next | **Decision sandbox**: "what if" cards (exercise options now, refinance, sell the rental, max the 401(k), Roth convert) that run the real engines side-by-side and show after-tax, cash-flow and estate effects. | Families make a handful of large decisions a year; this is where software beats spreadsheets. |
| Next | **Liquidity runway**: 12–24 month cash forecast from paychecks, scheduled payments, tax installments, premiums, tuition and known vests; warns before a shortfall. | The most common real-world failure is timing, not wealth. |
| Later | **Goal funding engine**: education, retirement, giving and housing goals with probability of success (Monte Carlo already exists) and the next best dollar recommendation. | Connects daily decisions to long-term outcomes. |

---

## Theme 3 — Tax as a year-round advantage

**Thesis:** tax is the largest controllable expense. Move from "estimate at filing" to "optimise all year".

| Horizon | Bet | Why it matters |
| --- | --- | --- |
| Now | **Safe-harbor tracker**: required estimated payments by jurisdiction vs. withholding to date, with the exact amount to pay before each due date. | Penalties are avoidable and painful. |
| Now | **Document completeness**: expected tax forms per year (from accounts, employers, K-1 entities, 1098s) with received / missing status, fed by the Vault. | Removes the April scavenger hunt. |
| Next | **Harvesting & lot selection** using Snowball lots: tax-loss harvesting candidates, wash-sale guard, gain budgeting against brackets. | Real dollars, measurable. |
| Next | **CPA collaboration mode**: an advisor-scoped grant with a review queue, comments on runs, and approval that promotes an estimate to `cpa_reviewed`. | Makes the professional relationship faster and auditable. |
| Later | **More rule packs and states** (multi-state residency, AMT edge cases, entity returns) — each with golden fixtures and a named reviewer before leaving `estimate`. | Breadth without compromising the "unsupported means unsupported" rule. |

---

## Theme 4 — Estate, legacy and continuity

**Thesis:** the platform's name is *Legacy*. The family's plan must work when the person who built it isn't available.

| Horizon | Bet | Why it matters |
| --- | --- | --- |
| Now | **Continuity readiness score** per person: wills, POAs, healthcare directives, beneficiary designations, insurance, digital access — what's current, stale or missing. | Simple, motivating, high consequence. |
| Next | **Beneficiary consistency checks**: compare account/policy beneficiaries with the estate plan and flag conflicts (e.g. a policy naming an ex-spouse, an account bypassing the trust). | One of the most common and costly estate mistakes. |
| Next | **Break-glass handbook**: a generated, access-controlled "if something happens" guide — who to call, where things are, what's automatic, what's not — shared with designated stewards via the existing break-glass flow. | Turns stored records into a usable plan under stress. |
| Later | **Family governance**: meeting notes, decisions, education modules for the next generation, gifting history and annual exclusion tracking. | Wealth transfer is as much about people as documents. |

---

## Theme 5 — Data that maintains itself

**Thesis:** the system is only as good as its freshness. Manual upkeep is the enemy of trust.

| Horizon | Bet | Why it matters |
| --- | --- | --- |
| Now | **Freshness SLOs per source** with a single data-health view (last sync, gaps, conflicting sources, unvalued items) and one-click fixes. | We already detect staleness; make it a managed product surface. |
| Now | **Statement intake → structured facts**: upload a policy statement, mortgage statement or brokerage statement and extract values (cash value, escrow, rates) into proposed updates for approval. | Extends the paystub pipeline to every recurring document. |
| Next | **Valuation automation**: scheduled property AVMs, vehicle values by VIN, private-fund NAV reminders, with confidence and source on every number. | Keeps the balance sheet honest without effort. |
| Next | **Email-in address** for bills, statements and notices (scanned, quarantined, extracted) — no new external egress, documents as data never instructions. | Lowest-friction capture path. |
| Later | **Entity resolution across sources**: one canonical record when Monarch, Snowball and statements describe the same account/holding, with field-level authority (already partly built) exposed and editable. | Eliminates double counting at the root. |

---

## Theme 6 — Built for a family, not a user

**Thesis:** a family office serves several people with different needs and permissions. The experience should adapt.

| Horizon | Bet | Why it matters |
| --- | --- | --- |
| Now | **Role-shaped Home**: principals see the full heads-up; dependents see their own accounts, IDs and tasks; advisors see their scoped queue. Built on existing grants. | Same data model, much better experience. |
| Next | **Assignments and delegation**: action items with an owner, due date, comments and handoff to a steward or assistant. | Real households divide the work. |
| Next | **Mobile-first capture**: snap a receipt/ID/insurance card, approve a decision, answer "did this happen?" from the phone (PWA). | Most capture moments happen away from a desk. |
| Later | **Household spending & giving views** that respect privacy between members (private scopes) while still producing family totals. | Families need shared truth without total visibility. |

---

## Theme 7 — Trust as a feature

**Thesis:** this system holds the family's most sensitive information. Security and transparency should be visible, not
just present.

| Horizon | Bet | Why it matters |
| --- | --- | --- |
| Now | **Access review**: a quarterly prompt listing every grant, advisor scope and integration token with last use, one-click revoke. | Least privilege only works if it's reviewed. |
| Now | **Provenance everywhere**: every figure shows source, as-of date and method on hover (the data already carries it). | Makes "why should I believe this number" answerable anywhere. |
| Next | **Tamper-evident audit export** and personal data export per member. | Supports professional review and portability. |
| Later | **Recoverability drills**: scheduled restore tests of encrypted backups with a report in Operations. | Backups that aren't tested don't exist. |

---

## How we'll measure success

- **Time to answer** common questions ("what do we owe in April?", "is the house insured enough?") — target: one screen.
- **Freshness**: share of the balance sheet valued within its source SLO; number of unvalued or stale items.
- **Obligations met**: action items resolved before due; zero missed renewals, payments or filings.
- **Surprises avoided**: tax balance due within a set band of the last projection; no liquidity shortfalls.
- **Trust**: share of figures with provenance; access reviews completed; zero cross-scope data exposures.

## Guardrails for every bet

1. Ship behind a feature flag when it depends on a new source, rule pack or external host; document egress in
   [docs/SECURITY.md](SECURITY.md).
2. New financial semantics come with golden fixtures and a CHANGELOG entry noting *implemented* vs *verified*.
3. Recommendations are explained and reversible; the platform never moves money or binds coverage.
4. Generated text (digests, answers, handbooks) cites the records it used and only uses data the reader can access.
