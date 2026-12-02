# MCP connector (Claude, ChatGPT)

Endpoint: `https://legacy.mcnutt.cloud/mcp` (Streamable HTTP, JSON responses). Discovery:
`/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`.

Connect: Claude → Settings → Connectors → Add custom connector (or ChatGPT → Settings → Connectors) → URL above → sign in
with McNutt Cloud → confirm with your authenticator → choose the workspace and untick any permissions you don't want.
A client that doesn't ask for specific scopes is offered all of them. To pick up new permissions on an existing
connection, disconnect and connect again. Disconnect any time in Legacy → Settings → Privacy & apps.

## Scopes
| Scope | Grants (intersected with your own access) |
| --- | --- |
| `wealth.read` | Daily briefing, net worth, accounts, real estate / assets / debts, insurance |
| `investments.read` | Positions, allocation, today's market move, futures and headlines |
| `plans.read` / `plans.run` | Plan summaries / run saved scenarios (results are projections) |
| `tax.read` | Tax runs, earnings and tax for a year, paid to date |
| `docs.search` | Document titles and *reviewed* fields only (never raw text) |
| `payroll.intake.write` | Submit paystubs for your review |
| `records.read` | Read any record type in the household, ledger, investments, payroll, real estate, assets, debt, tax, planning, insurance, governance and estate areas — identifiers omitted |
| `records.propose` | Propose creates, updates, key-document renewals and archives that you apply with one click |
| `docs.attach` | Upload documents you share; they are attached to a record only when you apply the proposal |
| `inbox.read` | Read email sent to your import addresses: the text and, after a clean virus scan, the attachments (PDF as an embedded file, images, CSV/text) |
| `alerts.read` | Action items, reminders and what's coming up |

## Tools
| Area | Tools |
| --- | --- |
| Daily | `get_daily_briefing`, `list_action_items`, `list_upcoming`, `list_alerts` |
| Wealth | `get_net_worth`, `list_accounts`, `get_holdings` (property · asset · liability), `get_insurance_overview` |
| Homes | `get_home_systems` (`records.read`): the home inventory — systems & fixtures, life, warranties, service, replacement cost vs policy limits |
| Investments | `get_portfolio`, `get_market_today` |
| Tax & planning | `get_tax_estimate`, `get_earnings_and_tax`, `get_plan_summary`, `run_plan_scenario`, `get_job_status` |
| Records | `describe_record_types`, `search_records`, `list_records`, `get_record` |
| Writing back | `propose_record_change`, `upload_document`, `submit_paystub_values`, `attach_paystub_copy`, `start_paystub_intake`, `get_intake_status`, `list_employments` |
| Documents | `search_documents` (+ `legacy://document/{id}` resources) |
| Emailed imports | `list_inbox`, `get_inbox_message`, `get_inbox_attachment` (`inbox.read`); `file_inbox_attachment`, `dismiss_inbox_message` (`docs.attach`) |

Tools outside the granted scopes are not listed and cannot be called. Every call is audited with the client id.

### Writing back (pull → propose → apply)
The assistant reads with `describe_record_types` / `get_record`, then calls `propose_record_change` with a structured
`change`:

```json
{ "title": "Record Q3 cash value", "details": { "source": "Q3 statement" },
  "change": { "action": "create", "type": "policy_values",
              "fields": { "policy_id": "01…", "as_of": "2026-09-30", "cash_value": "41250.17", "surrender_value": "39000" } } }
```

Fields are checked when proposed exactly as applying would check them (`ResourceService::preflight`: known and writable,
types and formats, allowed values, required fields including the per-kind Taxonomy attributes, references). An invalid
change is **rejected** with `{ "errors": [{ "field", "code", "message" }] }` and nothing is saved. Identifier fields (document
numbers, last 4) may be proposed from a document the user shared: they are encrypted in the proposal, shown as
"sealed" in the diff, never returned to the connector, and decrypted only when applied.
Updates, renewals and archives record the record's `edit_version` and current values. The proposal appears in Action items as a
field-by-field diff with **Apply change**; applying runs as the approving member with their own access and normal
validation, and fails with a conflict if the record was edited after the proposal. Free-form requests (no `change`) still
land as a decision to resolve by hand.

### Filing a document (read → match → upload → propose → apply)
When the user shares any document (registration, ID, policy, certificate, statement…), the assistant:
1. reads it itself and finds the record it belongs to with `search_records` / `list_records` / `get_record`;
2. stores it with `upload_document` (≤ 10 MB; quarantined and virus-scanned; PDFs with scripts are refused, so
   send an image of the page; to file one card from a sheet, crop it first and upload just that part). Preferred: call it
   without `file_base64` but with `sha256`/`bytes` and PUT the raw file to the returned one-time `upload_url` from the
   assistant's code sandbox (see *Sandbox uploads*); small files may go as `file_base64` with `sha256`;
3. calls `propose_record_change` with the values it read and `attach_document_ids: [document_id]`. Existing key
   documents (`person_documents`, `asset_documents`, `property_documents`) use `action: "renew"`, which moves the current
   details into the document's history; values that flow to the parent (a registration's plate and expiry) update it.

Applying links the file to the record's person, asset, property, policy or entity and sets the record's `document_id`.
Nothing is linked or changed before then.

### Paystubs from an assistant
When the assistant can read a paystub the user shared, `submit_paystub_values` sends the pay date, period and each line's
current/YTD amounts. The submission is validated strictly and **rejected** (nothing saved, field-level `errors`) for
unknown fields, non-numeric or negative amounts, missing gross/net, impossible dates, and any failed check: net vs.
gross − deductions, YTD below current, YTD progression, duplicate pay date. Only `net_components` and `ytd_progression`
may be acknowledged, with a reason, when the printed stub explains them. A valid submission creates a draft
(`engine = assistant`) in Action items at `/w/{workspace}/extractions/{id}` and replaces earlier unapproved drafts for
the same pay date. The paper copy: PUT it to `paper_copy.assistant_upload.upload_url`, call `attach_paystub_copy` later,
send `file_base64` + `sha256`, or the user attaches it via the 24-hour link or on the draft page. The file is
virus-scanned and stored as evidence; it is not re-extracted. Nothing changes payroll until the user approves the values.

### Sandbox uploads
Tool calls cannot carry large files reliably (an assistant would have to retype the base64). Tools that take a file
return `assistant_upload` instead: a one-time `PUT https://legacy.mcnutt.cloud/upload/{token}` (48 random characters,
60 minutes, single use, bound to the member, the connected app, the scope and what the file is for: a document's
title/type, a paystub draft, or a paystub to extract). The assistant sends the raw bytes from its code sandbox
(`curl -X PUT --data-binary @file -H "X-Content-SHA256: …"`); a SHA-256 or size mismatch is refused with what was
received and the URL stays usable. Revoking the app or suspending the member cancels pending URLs. The sandbox must be
allowed to reach `legacy.mcnutt.cloud` (Claude: Settings → Capabilities → code execution allowed domains). When it
cannot, the assistant fills the same URL with `send_upload_chunk`: the raw bytes split into ≤ 6000-byte chunks, each sent
as base64 with the chunk's SHA-256. A corrupted chunk is rejected on its own and re-sent; chunks are held encrypted in the
cache until the last arrives, then the file is stored exactly as a PUT would store it.

### Prompts
`prompts/list` offers `file_paystub`, `file_document` and `process_inbox`: step-by-step workflows (map fields, self-check, submit, fix
rejections, upload via URL with SHA-256) for the user to pick in the client. `home_inventory` builds the home inventory
(systems, warranties, service visits) from improvement invoices, manuals and emailed documents; `estimate_replacement_costs`
has the assistant research like-kind installed prices and propose `replacement_cost` with `replacement_cost_method: ai_research`
and cited sources (see [HOME_SYSTEMS.md](HOME_SYSTEMS.md)).

## Guarantees
- Read results are summaries with `as_of` dates; nothing the connector does changes records without approval in the app.
- Suspending a member, revoking a grant or disconnecting the app stops access on the next request.
- Document content is treated as untrusted data and is never executed as instructions.
- The only file contents shared over MCP are emailed-import attachments, and only with the `inbox.read` scope the user
  grants explicitly; they are returned after a clean scan, labelled untrusted, and each read is audited.
