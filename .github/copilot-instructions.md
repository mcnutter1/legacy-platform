# Copilot instructions — McNutt Legacy

Follow [AGENTS.md](../AGENTS.md). Summary of what matters most when generating code here:

- Laravel 12 / PHP 8.3 strict types in spirit; services are `final` and receive an `AccessContext`. Controllers stay thin.
- New record types are added to `app/Resources/Registry.php` (field DSL: `s` string, `t` text, `m` money, `d` date,
  `e:a|b` enum, `ref:table`, `j` json, `~` read-only, `!` required) plus a migration using the schema macros
  (`$t->root()`, `$t->wsRef()`, `$t->tracking()`). Then run `php artisan legacy:openapi`.
- Records with kinds (IDs, estate/Vault documents, assets) take their per-kind fields, labels, required attributes and
  hints from `app/Resources/Taxonomy.php` (`'variants' => Taxonomy::X`); add new kinds there, not as ad-hoc form logic.
- Any field or menu that links to another record uses `RefPicker` (API-fed) or `Combobox` + `recordOption()` (curated list)
  from `components/refPicker.tsx` — never a bare `<select>` of ids. Option text comes from `_title`/`_subtitle`, built in
  `app/Resources/RecordLabels.php` (add a case for every new type that can be linked to). When a reference must fit its
  record (a tranche of the event's grant), declare it in the Registry `'ref_filters'`: pickers narrow by it and
  `ResourceService` rejects mismatches.
- All API errors use `App\Support\ApiError` → `{ "error": { "code", "message", "details", "correlation_id" } }`.
- Mutations require `Idempotency-Key`; updates require `If-Match`. Privileged actions call `$this->privileged()` (fresh SSO + TOTP step-up).
- Heavy or untrusted work → enqueue a job type in `JobService::HANDLERS` with a handler implementing `JobHandler`
  (`authorization`, `runnerType`, `prepare`, `commit`). Python output is validated before commit inside a transaction.
- Python runners: pydantic models with `extra="forbid"`, `Decimal` money, no network, no DB, no filesystem outside the job dir.
- React: use hooks in `resources/js/api/hooks.ts` (`useWsQuery`, `useResourceList`, `useCommand`, `useJob`) and components in
  `resources/js/components`. Charts always have a table alternative (`ChartFrame`). Keep pages accessible (labels, roles, keyboard).
- Summary pages that can be scoped by date or owner put `<ScopeControls>` (`components/ownerScope.tsx`: as-of date, then the
  ownership checkbox dropdown) in `PageHeader`'s `scope` slot (top right, level with the title on every screen size), with `useOwners()` state sent as `owners=id,id` (empty = family).
  Other multi-select filters reuse the `.dropdown` / `.dropdown-trigger` / `.dropdown-panel` / `.dropdown-option` classes.
- Value-over-time charts use `TrendChart` (`components/trendChart.tsx`) with a `Segmented` range toggle above it.
- Record lists use `ResourceSection`: it has a Cards | Table toggle (remembered per type), clickable cards/rows that open
  the view/edit dialog, and an Add tile. Pass `card={(r) => ...}` for a custom card body (links inside use `CardLink`) and
  `noun` for the Add label; wrap a resource's standard section in one component (e.g. `IdDocumentsSection`) and reuse it.
- Files attached to a record use `DocumentsSection` (`components/documents.tsx`, subject type + id): the same Cards | Table
  view, a document dialog (rename role, unlink, open in Vault) and an Add dialog (upload with crop, or link from the Vault).
  Other card lists can use `CardGrid` + `ViewToggle`/`useView` from `components/resource.tsx`.
- Anything with a due date, expiry or missing required info should surface as an action item: add a source in
  `ActionItemService::items()` (key `kind:id`, the record to update) and a quick action in `components/actionItems.tsx`.
  Items that need a person's decision are `review_items` (they show as action items). Due-now items are emailed by
  `AlertService` — don't add separate alert rules.
- A home's mechanical systems, appliances and fixtures are `home_systems` (+ `home_system_warranties`, `home_system_services`)
  under the property; kinds, lifespans, service intervals, coverage class and price bands live in `Taxonomy::HOME_SYSTEM_CATALOG`
  and the inventory maths in `HomeSystemService` (docs/HOME_SYSTEMS.md). Add kinds there, not in UI code.
- Never use real names, SSNs, account numbers or addresses in examples or tests.
- Tests: PHP feature tests use `Tests\TestCase` helpers (`makeUser`, `makeWorkspace`, `signIn`, `send`, `wsUrl`).
- Report packages live in `app/Services/Reports/Packages.php` (`KINDS` + one method each returning titled sections, highlights and a
  methodology note; read through `ResourceService` and print names, never ids). `ReportService` zips the formatted PDF, one CSV per
  section and the manifest, and stores the PDF on its own too. When a new domain lands, add it to the relevant package and to the
  `RecordReport` dossier for its record type.
