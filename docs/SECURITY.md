# Security & threat model

## Assets
Family financial records, tax documents, identity fields (SSN last-4, contacts, addresses), estate plans, vault files,
access grants, OAuth tokens, `APP_KEY`, `VAULT_ROOT_KEY`, backup key, DB credentials.

## Actors and trust boundaries
| Actor | Trust | Controls |
| --- | --- | --- |
| Family member (principal/member/dependent) | Authenticated, least privilege | Grants per scope/domain/action/year; redaction of sensitive fields |
| Administrator | Manages membership, **no implicit data access** | Step-up for access changes; audited |
| Advisor (CPA, attorney, broker) | Time-boxed | Grants must expire; year-limited tax grants; export links with access code |
| Connected app (ChatGPT) | Delegated, narrow | OAuth scopes ∩ member grants; read summaries; writes are proposals |
| Sibling apps on the host | Untrusted neighbors | Separate Unix user, FPM pool/socket, DB user, 0700/0750 dirs, open_basedir |
| Document content | **Untrusted input** | Never treated as instructions; quarantined until scanned; active PDF content rejected |

## Threats → mitigations
| Threat | Mitigation | Test |
| --- | --- | --- |
| Cross-workspace data access / IDOR | Workspace route binding to active membership; composite FKs; `constrain()` everywhere; 404 for invisible | `AuthorizationTest::test_workspaces_are_isolated…` |
| Over-broad family visibility | Deny-by-default grants; admins get nothing implicitly; expiry; steward approval | `…administrators_get_no_implicit…`, `…expired_grants…` |
| Sensitive field leakage via list/aggregate/export | Registry `sensitive` redaction; aggregates computed over constrained rows; report redaction options | `…redact_sensitive_fields` |
| Session theft / stale SSO | `__Host-` cookie, Secure, HttpOnly, SameSite=Lax, encrypted session; 5-min revalidation; 12 h absolute; fail closed | — |
| Privileged action by hijacked session | Fresh central revalidation + TOTP step-up (once per sign-in session by owner decision, bounded by the 60-minute idle and 12-hour absolute session limits; set `STEPUP_TTL_SECONDS` to re-ask more often) for grants, invites, approvals, exports, legal hold, purge | `…privileged_actions_require_step_up` |
| CSRF | Laravel CSRF on web + API (same-origin header); OAuth/MCP endpoints use bearer/PKCE instead | — |
| Replay / double submit | Idempotency keys bound to request hash; `If-Match` versions | `IdempotencyAndConcurrencyTest` |
| OAuth code/token theft | PKCE S256 only; 60 s single-use codes; audience-bound tokens; refresh rotation + family revocation on reuse; redirect host allow-list | `OAuthMcpTest` |
| Prompt injection via documents/MCP | Extraction uses strict JSON schema; outputs are drafts needing human approval; MCP returns structured summaries only | — |
| Malicious uploads | MIME sniffing allow-list, PDF active-content rejection, pixel/page limits, macro workbook rejection, quarantine until ClamAV scan, CSP sandbox on downloads | `VaultTest` |
| Vault compromise at rest | Per-file XChaCha20-Poly1305 with wrapped DEK; key outside DB/backups; integrity hash on decrypt | `VaultTest` |
| Stolen disk, snapshot, env file or backup | `APP_KEY` and the vault key exist only KMS-encrypted (`KMS_SECRETS`), unwrapped by the instance role (IMDSv2, hop limit 1) and cached in tmpfs for an hour; key use is logged in CloudTrail and revocable | `BackupAndKeysTest::test_keys_live_only_in_the_kms_keyring…` |
| Database read by someone with DB access | Confidential columns (`Registry::CONFIDENTIAL`: notes, contact details, medical, estate terms, ID/document details, extraction results, locations of originals) sealed with AES-256 under the KMS-held key; an hourly sweep seals anything written in the clear. Names, amounts, dates and matching keys stay clear for queries | `BackupAndKeysTest::test_confidential_fields…` |
| Ransomware / host loss | Hourly snapshots to S3 with Object Lock (compliance, 30 days), per-snapshot KMS data keys plus SSE-KMS, server role cannot delete; verified daily, restore-drilled weekly | `BackupAndKeysTest::test_snapshot_verify_drill…` |
| Download link leakage | 48-char single-use tokens, 120 s TTL, bound to user, access re-checked at redemption; tokens redacted from Apache logs | `VaultTest` |
| Document previews | 600 px JPEG built by the worker after a clean scan (PDF first page rendered by the sandboxed runner with pdfium, then re-decoded and re-encoded by GD); encrypted with the version's own data key so rotation and purge cover it; served only to members with vault read on the scope, never for quarantined/rejected files; `private` cache. Previews of ID scans are legible, the same as the file | `VaultThumbnailTest`, `test_thumbnail.py` |
| CSV/Excel formula injection in reports | `ReportService::cell` prefixes `= + - @ \t \r` | `SafetyHelpersTest` |
| Runner escape / resource exhaustion | No runner from FPM (`proc_open` disabled); CLI runner `-I`, minimal env, rlimits (CPU, AS, files), job-dir confinement, output cap, timeouts within lease | runner `test_contract.py` |
| Stale authority in background jobs | Initiator re-authorized at execution; suspended members fail closed | `ComputeJobsTest::…fail_closed…` |
| Audit tampering | Hash chain per workspace; append-only usage; metadata sanitized | `…audit_chain…`, `SafetyHelpersTest` |
| Secrets in logs | Query strings never logged by Apache; token paths redacted; audit redaction regex; health masked | `…health_is_masked` |
| Assistant upload URL misuse | `PUT /upload/{token}`: 48-char random single-use capability, 60 min TTL, bound to member + OAuth client + scope + purpose; app revocation or member suspension voids it; SHA-256/size verified; 10 MB; same vault quarantine/scan/MIME rules; 30 requests/10 min per IP; audited | `OAuthMcpTest::test_strict_validation_and_sandbox_uploads…` |
| Server Manager helper abuse | HMAC-signed requests only (±300 s, single-use nonce, plaintext token header ignored), 20 failures/10 min per IP; pairing gated by manager-signed Ed25519 unlock + claim; secret encrypted with `APP_KEY`; operational metadata only, read-only commands, no `migrate` | `ServerManagerHelperTest` |
| Server-side request forgery / hostile images via logo & photo lookup | Only the `media.resolve` job fetches; `SafeFetch` allows https only, resolves DNS itself and pins the connection to a public address on every redirect hop, caps size and time; images are decoded by GD and re-encoded to WebP (no SVG), served with CSP sandbox + nosniff, readable only through a visible record; provider keys encrypted, redacted from stored URLs, never returned | `MediaTest` |
| Supply chain | Locked composer/npm/python deps; offline wheelhouse with SHA256SUMS; CI audit + secret scan | CI |
| Neighbor app compromise | Separate user/pool/DB user; env 0640 root:mcnutt-legacy; vault 0700; code root-owned (app cannot modify) | `deploy/server/preflight.sh` |
| Emailed imports (spoofing, malware, injection) | SES virus FAIL dropped; unknown recipients dropped; sender must be on the address's list **and** pass DMARC (or SPF+DKIM) or the message is *held*; MIME parsed in the no-network runner; attachments go through vault MIME/PDF checks and the malware scan and stay hidden (`inbox_pending`) until filed; raw mail in a TLS-only SES-write-only bucket, expired after 7 days; server role can only read `inbound/*` and the queue; text shown as plain text (no HTML, links or images loaded); MCP gets contents only with `inbox.read`, after a clean scan, labelled untrusted, audited | `InboundMailTest`, `OAuthMcpTest::test_assistant_reads_and_files_emailed_imports`, `runners/tests/test_mail.py` |

## Known limitations / residual risk
- Audit chain can fork under truly concurrent writes in the same workspace (both link to the same predecessor). Forks are
  detectable; a verifier should treat a fork as "concurrent" not "tampered".
- ClamAV is not installed on the host today; uploads are marked `unscanned` and released. Set `VAULT_REQUIRE_SCAN=true`
  after installing `clamav-daemon`.
- OpenAI extraction is off by default; enabling it sends document images to OpenAI under the workspace's consent.
- Asset AI valuation is off by default (`ASSET_AI_VALUATION_ENABLED`). When on, the `asset.revalue` job sends only an
  asset's descriptive attributes (kind, make, model, year, materials, condition, mileage, purchase price and month) to
  AWS Bedrock in our own account via the instance role — never names, descriptions, serials/VINs, plates, locations or
  owners. Answers are schema-forced, bounds-checked and stored as estimates (see `docs/ASSET_VALUATION.md`).
- Vehicle "Decode VIN" sends the VIN (only) to NHTSA's public vPIC service when a person with VIN access asks
  (rate-limited); results are proposals. The AI trims/options catalog sends only kind, make, model, year and trim.
- Property lookup sends the typed address (or municipality/block/lot) to `geocoding.geo.census.gov` and
  `services2.arcgis.com` (NJOGIS parcels), and to `api.rentcast.io` / `api.bridgedataoutput.com` only when their keys are
  set. Results are cached 24 h; owner names are not stored. Zillow, Realtor.com and the Monmouth/Ocean clerk systems are
  outbound links only (no scraping). Requests are rate-limited (20/min/user) and require real-estate write access.
- Investments' pre-open view fetches four index-futures quotes (ES, NQ, YM, RTY) from `query1.finance.yahoo.com`
  (unofficial, delayed, cached 60 s server-wide). Only those fixed symbols are requested; no holdings or user data leave
  the server, and portfolio impact is computed in the browser. Disable with `MARKET_FUTURES_ENABLED=false`.
- Investments' live day change and movers fetch delayed quotes for the ticker symbols currently held from the same host
  (`/v8/finance/spark`, cached 60 s while the market is open, 10 min otherwise). The symbol list is derived server-side
  from holdings the user can read; clients can't supply symbols. This discloses *which* tickers are held (not quantities,
  values, accounts or identities) to Yahoo, linked only to the server's IP. Disable with `MARKET_QUOTES_ENABLED=false`.
- Home's "What's moving" asks the same host's news search for up to four held symbols (picked server-side by today's move)
  and `^GSPC`; only the symbols are sent. Headlines are third-party text shown as plain text, never instructions; links are
  kept only when https and open with `noopener noreferrer`. Disable with `MARKET_NEWS_ENABLED=false`.
- Security drill-downs and the dividend breakdown fetch daily/weekly price history and per-share dividend history
  (`/v8/finance/chart/{symbol}`, prices cached 15–60 min, dividends 12 h) for securities in the workspace's instruments
  list only (the symbol is resolved server-side from an instrument the user can open; no free-form symbols). Only the
  ticker is sent. Covered by `MARKET_QUOTES_ENABLED=false`.
- MCP integrations (Monarch, Snowball) call only allow-listed hosts (`api.monarch.com`, `snowball-analytics.com`); server URLs
  and every OAuth endpoint the provider advertises are checked against that list, redirects are not followed. Monarch uses
  OAuth 2.1 + PKCE with dynamic client registration and requests only `mcp:read`; Snowball keys are sent only in the
  `X-API-Key` header (the key-in-URL form is rejected). Credentials/tokens are encrypted with `APP_KEY` in
  `source_connections.credential_encrypted`, never returned by the API (only a short hint), and entering or approving them
  requires step-up. Tool output is parsed as data only; nothing is forwarded to a model. Rotating `APP_KEY` requires
  re-entering integration credentials.
- County records (Monmouth): `tax1.co.monmouth.nj.us` record cards and `oprs.co.monmouth.nj.us` index searches, run as a
  background job per property with an identifying user agent and pacing. Robots.txt on the tax-board host is not honored
  by owner decision. Grantor/grantee names are stored as identity-sensitive fields.
- County records (Ocean): `tax.co.ocean.nj.us` tax-list search + detail (one search and one detail request per run, same
  job, user agent and pacing). Owner names and mailing addresses on the page are not parsed or stored. The Ocean County
  Clerk search is protected by reCAPTCHA and is deliberately not automated (link only).
- ID and vital-record numbers (`person_documents.number_last4`) keep at most the last 4 characters, encrypted at rest and
  redacted without the `identity` sensitivity domain; the people/entity summary endpoints never return them. Medical and
  emergency details (`person_medical`: blood type, allergies, medications, conditions, notes) are identity-redacted too.
- McNutt Cloud requires password + TOTP + passkey for the `legacy` app and asserts the methods in the signed callback
  `amr`; the app rejects sign-ins missing `AUTH_REQUIRED_AMR` (production: `passkey`) and records `amr` on `auth.login`.
  The validate endpoint does not carry `amr`, so the app keeps its own TOTP step-up for privileged actions only.
- Backups exclude `legacy.env` by design; losing the escrowed env makes vault files unrecoverable.
