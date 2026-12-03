# Operations runbook

Host: shared McNutt Cloud server (`ubuntu@login.mcnutt.cloud`, 34.234.75.3). App URL: https://legacy.mcnutt.cloud

## Layout
| Path | Owner | Purpose |
| --- | --- | --- |
| `/opt/mcnutt-legacy/releases/<ts>-<sha>` | root (read-only) | Immutable releases (vendor, public/build, runners/.venv) |
| `/opt/mcnutt-legacy/current` | symlink | Active release |
| `/etc/mcnutt-legacy/legacy.env` | root:mcnutt-legacy 0640 | All secrets/config (DB, SSO, notifications). After KMS sealing, `APP_KEY`/`VAULT_ROOT_KEY` are blank and `KMS_SECRETS` holds them KMS-encrypted |
| `/run/mcnutt-legacy/keyring.json` | mcnutt-legacy 0600 (tmpfs) | One-hour cache of the KMS-unwrapped keys; memory only, gone on reboot (`/etc/tmpfiles.d/mcnutt-legacy.conf`) |
| `/etc/mcnutt-legacy/backup.key` | root 0600 | Backup encryption key |
| `/var/lib/mcnutt-legacy/{storage,vault,jobs}` | mcnutt-legacy | Laravel storage, encrypted vault, job scratch |
| `/var/lib/mcnutt-legacy/storage/app/media` | mcnutt-legacy | Logos and photos (WebP, public sources; re-fetchable). Synced to the S3 `media/` prefix by the daily backup |
| `/var/log/mcnutt-legacy` | mcnutt-legacy | php-fpm, scheduler, backup logs |
| `/var/backups/mcnutt-legacy` | root 0700 | Encrypted backups (35 days) |
| `/etc/php/8.3/fpm/pool.d/mcnutt-legacy.conf` | root | Dedicated pool, socket `/run/php/mcnutt-legacy.sock` |
| `/etc/apache2/sites-available/legacy.mcnutt.cloud.conf` | root | Vhost |
| `/etc/cron.d/mcnutt-legacy` | root | `schedule:run` each minute, backup 02:45, restore drill Sun 04:15 |

## Routine
| Task | Command |
| --- | --- |
| Read-only check | `./deploy.sh preflight` |
| Deploy current commit | `./deploy.sh` (or `scripts/update.sh`) |
| Roll back | `./deploy.sh rollback` |
| Status | `./deploy.sh status` |
| Artisan on server | `cd /opt/mcnutt-legacy/current && sudo -u mcnutt-legacy php artisan <cmd>` |
| Run queued jobs now | `… artisan legacy:work interactive --once` |
| Backup now | `sudo /usr/local/sbin/mcnutt-legacy-backup` |
| Test email delivery | `… artisan legacy:notifications-test you@example.com` (generic message, prints provider status/id) |
| Restore drill | `sudo /usr/local/sbin/mcnutt-legacy-restore-check` |
| Renew/issue TLS | `sudo /usr/local/sbin/mcnutt-legacy-letsencrypt` |
| Rotate vault key | add old key to `VAULT_PREVIOUS_KEYS=id:b64`, set new `VAULT_ROOT_KEY`/`VAULT_ROOT_KEY_ID`, `artisan config:cache`, `artisan legacy:vault-rewrap` |
| Offsite snapshot now | `… artisan legacy:backup run` (hourly by the scheduler; `verify`, `drill`, `list [--from-store]`) |
| Restore one record | Settings → Backups & restore → Restore a record (preview, then restore; step-up; audited) |
| Bulk restore | `… artisan legacy:restore <snapshot> [--table=…] [--workspace=…] [--mode=missing\|overwrite] [--vault] [--dry-run]` (takes a fresh snapshot first) |
| Seal plaintext confidential fields | `… artisan legacy:seal-fields` (hourly by the scheduler; `--dry-run` counts) |
| Build document previews | `artisan legacy:vault-thumbnails` (missing only; `--force` rebuilds). New uploads get one after their scan |

## First production setup (after first deploy)
1. McNutt Cloud app `legacy` is registered (callback `https://legacy.mcnutt.cloud/auth/callback`, MFA required);
   `AUTH_APP_ID` / `AUTH_APP_SECRET` are set in `legacy.env`.
2. Role mapping (`LEGACY_ROLE_MAP`, default `admin:administrator,family:member,ice:emergency_contact`): on each sign-in
   and revalidation, verified McNutt Cloud roles create or update the member's workspace membership. `admin` may also
   create workspaces (`LEGACY_CREATOR_ROLES`). `guest`/`vault` are unmapped. Family members get only their own private
   scope; joint data still needs an explicit grant. Losing all mapped roles suspends the membership (never the last
   administrator). Changing a member's role in Access pins it so McNutt Cloud no longer overrides it.
   Grant McNutt Cloud app access for `legacy` to each person in the login admin (deny by default).
3. `NOTIFICATIONS_API_TOKEN` is the McNutt Cloud system key `legacy-api-key` (role `notification-sender`); it must also have
   app access to `notifications`, otherwise the API answers 401 `invalid_api_key`. Then
   `sudo -u mcnutt-legacy php artisan config:cache` (from `current`), sign in,
   enroll the authenticator (Settings → Security), create the workspace.
4. Property lookup works without keys (Census geocoder + NJOGIS MOD-IV parcels). Optional AVMs: `RENTCAST_API_KEY`
   (RentCast) and `BRIDGE_ZESTIMATE_TOKEN` (Zillow via Bridge Interactive, requires their data agreement). Set
   `PROPERTY_LOOKUP_ENABLED=false` to disable outbound lookups entirely. AVM results arrive as *proposed* valuations
   that a person must accept.
5. Live integrations: set `FEATURE_MONARCH_API=true` / `FEATURE_SNOWBALL_API=true`, then in the app open Wealth →
   Integrations, add a connection and follow the provider steps shown there (Monarch: Connect → sign in → Read only;
   Snowball: Profile → MCP → Generate key → paste). Test → Preview → Approve. Approved connections sync hourly-checked by
   `legacy:tick integrations` (default every 24 h per connection) as the approving member; their access is re-checked
   when the job runs. Staged transactions wait in Imports unless auto-commit is enabled. The Monarch OAuth redirect is
   `${APP_URL}/integrations/oauth/callback` (registered automatically).
6. Escrow `legacy.env` + `backup.key` offline (two places). Configure `OFFSITE_RSYNC_TARGET` for offsite copies.
7. Have a CPA review and approve tax rule packs (Tax → Rule packs) before relying on "calculated" status.
8. AWS key custody and offsite snapshots (see below).
9. Asset AI valuation (optional): the instance role has the inline policy `legacy-bedrock-asset-valuation` allowing
   `bedrock:InvokeModel`/`bedrock:Converse` on `inference-profile/us.anthropic.claude-*` and `foundation-model/anthropic.claude-*`.
   Pick an *active* model (older ones are marked Legacy by Anthropic and refuse accounts that have not used them in 30
   days): test candidates from CloudShell with `aws bedrock-runtime converse`, set `ASSET_AI_VALUATION_MODEL` (default
   `us.anthropic.claude-sonnet-5-5`) and `ASSET_AI_VALUATION_ENABLED=true`, then `config:cache`. Estimates run in the bulk
   queue (daily tick `asset_values`, 30-day refresh). Disable by setting it back to `false`. See `docs/ASSET_VALUATION.md`.

## AWS KMS key custody and S3 snapshots

**One-time setup** (from a Mac with an AWS admin profile: `brew install awscli && aws configure`):
1. `./deploy/aws/setup.sh` — creates (or reuses) the IAM role `mcnutt-legacy-server` with an instance profile attached
   to the server (IMDSv2 only, hop limit 1), the KMS key `alias/mcnutt-legacy` (yearly rotation; only that role can use it,
   and only with encryption context `app=mcnutt-legacy` or via S3), and the bucket `mcnutt-legacy-backups-<account>`:
   versioned, Object Lock **compliance mode 30 days** (no one, including root, can delete or overwrite a snapshot for
   30 days), public access blocked, ACLs disabled, SSE-KMS by default, TLS-only, uploads must name the key, the server
   role cannot delete or change retention, and lifecycle keeps hourly 3 days, daily 90 days, monthly 7 years (Glacier IR).
   Policy templates: `deploy/aws/*.json`.
2. Add the printed lines (`AWS_DEFAULT_REGION`, `KMS_KEY_ID`, `BACKUP_S3_BUCKET`, `BACKUP_S3_PREFIX`) to `legacy.env`.
3. `sudo /usr/local/sbin/mcnutt-legacy-kms-seal --escrow /root/legacy-keys.escrow` — seals `APP_KEY` and the vault key
   into `KMS_SECRETS`, blanks them in `legacy.env`, rebuilds the config cache and reloads FPM. It asks for an escrow
   passphrase (Argon2id); copy the escrow file offline (two places), keep the passphrase separately, then
   `shred -u /root/legacy-keys.escrow /etc/mcnutt-legacy/legacy.env.pre-kms`.
4. `… artisan legacy:backup run && … artisan legacy:backup verify && … artisan legacy:backup drill`; check Settings →
   Backups & restore.

**How it works.** The keys exist on disk only as KMS ciphertext; the app unwraps them with the instance role at boot and
caches them for an hour in memory-backed `/run`. A stolen disk, snapshot, `legacy.env` or backup is unreadable without
the role; every unwrap is in CloudTrail; disabling the key (or detaching the role) cuts access immediately. Each hourly
snapshot exports every table (one consistent read) as gzipped JSON lines encrypted with its own KMS data key
(XChaCha20-Poly1305), then S3 encrypts again with SSE-KMS. Confidential columns stay sealed inside it. New vault files
(already encrypted) are copied incrementally. The manifest is HMAC-signed and carries the KMS-wrapped keyring, so a
rebuild needs only the AWS account. Daily: download, checksum, decrypt and count every table, check every referenced vault
file, decrypt one end to end, open sealed fields. Weekly: rebuild the snapshot into a throwaway SQLite database with the
current migrations and check counts and invariants. The local `mcnutt-legacy-backup` (daily mysqldump) stays as a second copy.

**Disaster recovery.** New server with the `mcnutt-legacy-server` instance profile → deploy → put `KMS_SECRETS` (from any
snapshot manifest) and the AWS lines into `legacy.env` → `artisan migrate` → `artisan legacy:backup list --from-store` →
`artisan legacy:restore <snapshot> --vault --force`. If the KMS key itself is lost: `sudo php artisan legacy:kms-recover
<escrow file>` seals the escrowed keys under a new key. RPO 1 hour, RTO about an hour.

## Emailed imports (SES → S3 + SNS → SQS)
Setup is `deploy/aws/INBOUND_EMAIL.md` (CloudShell). It creates the following:
- SES domain identity with Easy DKIM, plus MX and DKIM records in Route 53.
- A receipt rule (TLS required, spam and virus scan) added to the active rule set.
- Bucket `mcnutt-legacy-inbound-<account>` (SSE-S3, TLS-only, SES-only writes, 7-day expiry).
- KMS-encrypted SNS topic → SQS queue (SSE-SQS, 5 receives then the `-dlq`).
- Inline role policy `mcnutt-legacy-inbound` (receive/delete on the queue, `GetObject` on `inbound/*`).

Then set `INBOUND_MAIL_QUEUE_URL`, `INBOUND_MAIL_BUCKET`, `INBOUND_MAIL_DOMAIN` and `INBOUND_MAIL_REGION` in `legacy.env`. These are not secrets.

`legacy:tick inbound` (every minute) drains the queue and queues `inbox.parse` jobs. Unknown recipients and virus-flagged mail are dropped and audited; failed parses show as *Failed* in the inbox. Messages that keep failing land in the dead-letter queue. Inspect them with `aws sqs receive-message --queue-url <dlq>` in CloudShell, fix the cause, then redrive from the SQS console.

## Server Manager (manage.mcnutt.cloud)
Helper: `POST https://legacy.mcnutt.cloud/srvmgr/helper` (register this full URL as the helper URL). Actions: `health`,
`stats` (counts only), `version`, `components` (database, worker, runner, vault, key custody, S3 snapshots, sign-in),
`commands`/`command` (read-only `backup.status`, `jobs.status`, `keys.status`), `maintenance`. `migrate` is refused
(deploy only); `logs` returns nothing (the manager reads the Apache log; the app stores only hashed IPs).
Only HMAC-signed requests are accepted (±300 s, single-use nonce); the plain `X-Srvmgr-Token` header is ignored.
Pairing: open the helper URL, paste an unlock token from Server Manager → Apps → Pair app, paste the enrollment payload
back. The secret is generated by the app and kept encrypted with `APP_KEY` in `storage/app/srvmgr/state.json`; to
re-pair, delete that file. Optional `SRVMGR_ALLOWED_IPS` restricts callers; `SRVMGR_ENABLED=false` turns it off.

## SLOs and signals
p95 authenticated read < 500 ms; jobs visible within one cron cycle; offsite snapshots hourly (RPO 1 h), restore ≤ 4 h (RTO).
Signals: `/health` (masked), Settings → Operations (job counts, oldest queued job, outbox, delivery failures, backup status),
`/var/log/mcnutt-legacy/*.log`, `storage/logs/laravel-*.log` (JSON-safe, correlation ids).

## Incident playbooks

**Compromised session or device** — Access → member → Suspend (ends sessions, revokes OAuth tokens immediately).
Ask the member to sign out everywhere at McNutt Cloud. Review Activity → Audit log for the member; rotate any exported links
(Reports → Shared links → Revoke).

**Revoked/failed integration (SSO, notifications, OpenAI)** — SSO outage fails closed (users see "sign-in unavailable"); nothing
to do but wait/escalate. Notifications: deliveries go `failed`/`delivery_unknown`; fix token, then Settings → Operations → Resend.
OpenAI: set `OPENAI_EXTRACTION_ENABLED=false`, `config:cache`; extraction falls back to the PDF text layer.

**Stale tax rules** — New IRS/NJ guidance: update the pack JSON + `docs/TAX_RULES.md` + fixtures, deploy, and have the reviewer
approve. Old runs keep their pack hashes; re-run affected units.

**Bad import** — Imports → batch → Reverse (archives every transaction created by the batch, audited). Fix the profile/mapping,
re-import; fingerprints prevent duplicates.

**Queue saturation / stuck jobs** — Settings → Operations shows oldest queued job. Check `scheduler.log`; run
`legacy:work interactive --once` manually. Expired leases are recovered automatically with backoff. Cancel runaway jobs
(Activity → My jobs). Per-workspace concurrency is `RUNNER_MAX_PER_WORKSPACE`.

**Provider/host outage** — If the shared host is down: restore the newest backup to any Ubuntu 24.04 host with PHP 8.3 +
MySQL 8 + Python 3.12 using `./deploy.sh` (pointed at the new host via `DEPLOY_HOST`) and the escrowed `legacy.env`,
then import `database.sql` and extract `vault.tar` into `/var/lib/mcnutt-legacy/` (see restore steps below).

**Failed restore drill** — `restore-check` exits non-zero and logs the reason (checksum/HMAC, schema import, unbalanced journal,
missing vault ciphertext). Take a fresh backup, re-run the drill, investigate before the next deploy.

## Full restore (incident action; requires write pause)
1. `./deploy.sh` a release matching the backup's `RELEASE` (or newer) to the target host.
2. Stop the scheduler: comment out the line in `/etc/cron.d/mcnutt-legacy`.
3. Decrypt: verify `.sha256` and `.hmac`, then `openssl enc -d -aes-256-cbc -pbkdf2 -iter 300000 -pass file:/etc/mcnutt-legacy/backup.key -in <file> | tar -xz`.
4. `mysql mcnutt_legacy < database.sql`; `tar -xf vault.tar -C /var/lib/mcnutt-legacy/`; `chown -R mcnutt-legacy: /var/lib/mcnutt-legacy/vault`.
5. Ensure the escrowed `legacy.env` (same `APP_KEY`, `VAULT_ROOT_KEY`) is in place; `artisan config:cache`; re-enable cron.
6. Verify: `/health`, sign in, open a vault document, run a tax forecast.

## Shared-host etiquette
Never restart Apache/PHP-FPM (reload only, after configtest). Never edit other apps' files. Keep `pm.max_children` modest (8)
and runner threads at 1. Check `./deploy.sh preflight` output for collisions before changing deploy scripts.
