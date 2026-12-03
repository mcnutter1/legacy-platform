<?php

$csv = fn (?string $v) => array_values(array_filter(array_map('trim', explode(',', (string) $v))));

return [
    'release' => env('LEGACY_RELEASE', 'dev'),

    'auth' => [
        'driver' => env('AUTH_DRIVER', 'mcnutt'),
        'login_base' => env('AUTH_LOGIN_BASE', 'https://login.mcnutt.cloud'),
        'app_id' => env('AUTH_APP_ID'),
        'app_secret' => env('AUTH_APP_SECRET'),
        'expected_issuer' => env('AUTH_EXPECTED_ISSUER', 'https://login.mcnutt.cloud'),
        'validate_endpoint' => env('AUTH_VALIDATE_ENDPOINT', 'https://login.mcnutt.cloud/api/validate.php'),
        'login_url_template' => env('AUTH_LOGIN_URL_TEMPLATE', '{login_base}/?return_url={return_url}&app_id={app_id}'),
        'logout_url_template' => env('AUTH_LOGOUT_URL_TEMPLATE', '{login_base}/logout_confirm.php?token={token}&return_url={return_url}'),
        'revalidate_seconds' => (int) env('AUTH_REVALIDATE_SECONDS', 300),
        'fresh_seconds' => (int) env('AUTH_FRESH_SECONDS', 60),
        'callback_max_age_seconds' => (int) env('AUTH_CALLBACK_MAX_AGE_SECONDS', 120),
        // Sign-in methods McNutt Cloud must assert in the signed callback (e.g. "passkey,totp").
        'required_amr' => $csv(env('AUTH_REQUIRED_AMR', '')),
        'validate_on_callback' => (bool) env('AUTH_VALIDATE_ON_CALLBACK', true),
        'allowed_principal_types' => ['user'],
        'http_timeout' => (int) env('AUTH_HTTP_TIMEOUT', 8),
        'absolute_session_hours' => (int) env('AUTH_ABSOLUTE_SESSION_HOURS', 12),
        'email_is_verified' => (bool) env('AUTH_EMAIL_IS_VERIFIED', false),
        // Central principals (uid) allowed to create workspaces. Empty = nobody; "*" = any signed-in user.
        'workspace_creators' => $csv(env('LEGACY_WORKSPACE_CREATORS', '')),
        // Verified McNutt Cloud roles allowed to create workspaces, and central role => workspace role mapping.
        'creator_roles' => $csv(env('LEGACY_CREATOR_ROLES', 'admin')),
        'role_sync' => (bool) env('LEGACY_ROLE_SYNC', true),
        'role_map' => collect($csv(env('LEGACY_ROLE_MAP', 'admin:administrator,family:member,ice:emergency_contact')))
            ->mapWithKeys(fn ($pair) => [explode(':', $pair, 2)[0] => explode(':', $pair, 2)[1] ?? null])->filter()->all(),
    ],

    'stepup' => [
        'required' => (bool) env('STEPUP_REQUIRED', true),
        'ttl_seconds' => (int) env('STEPUP_TTL_SECONDS', 0),
        'issuer' => env('STEPUP_TOTP_ISSUER', 'McNutt Legacy'),
    ],

    // Server Manager helper (POST /srvmgr/helper). Pairing verifies manager tokens offline with its public key.
    'srvmgr' => [
        'enabled' => (bool) env('SRVMGR_ENABLED', true),
        'manager_pubkey' => env('SRVMGR_MANAGER_PUBKEY', 'ZvGoIem5dIedvhNu_G3m7RmI3oFk0kv6e414Z2CmKKY'),
        'helper_token' => env('SRVMGR_HELPER_TOKEN'),
        'allowed_ips' => $csv(env('SRVMGR_ALLOWED_IPS', '')),
        'state_path' => env('SRVMGR_STATE_PATH', storage_path('app/srvmgr/state.json')),
    ],

    // Logos and photos (re-encoded WebP, outside the web root, served only through an authorized route).
    'media' => [
        'root' => env('LEGACY_MEDIA_STORAGE', storage_path('app/media')),
        'max_download_bytes' => (int) env('MEDIA_MAX_DOWNLOAD_BYTES', 12 * 1024 * 1024),
        'timeout' => (int) env('MEDIA_TIMEOUT', 15),
        'logo_size' => 512,
        'photo_width' => 1600,
        // Records resolved per background run, and how long before an unresolved record is searched again.
        'batch' => (int) env('MEDIA_BATCH', 60),
        'retry_days' => (int) env('MEDIA_RETRY_DAYS', 30),
    ],

    'vault' => [
        'root' => env('LEGACY_PRIVATE_STORAGE', storage_path('app/private-vault')),
        // Base64 32-byte key-encryption key; independent of APP_KEY so key custody can be separated.
        'root_key' => env('VAULT_ROOT_KEY'),
        'root_key_id' => env('VAULT_ROOT_KEY_ID', 'k1'),
        'previous_keys' => env('VAULT_PREVIOUS_KEYS', ''), // "id:base64,id:base64" for rotation
        'max_bytes' => (int) env('VAULT_MAX_BYTES', 25 * 1024 * 1024),
        'max_pages' => (int) env('VAULT_MAX_PAGES', 400),
        'max_pixels' => (int) env('VAULT_MAX_PIXELS', 60_000_000),
        'scanner' => env('VAULT_SCANNER', 'auto'), // auto|clamd|clamscan|none
        'require_scan' => (bool) env('VAULT_REQUIRE_SCAN', false),
        'download_ttl_seconds' => (int) env('VAULT_DOWNLOAD_TTL', 120),
        'job_dir' => env('LEGACY_JOB_DIR', storage_path('app/jobs')),
    ],

    'runner' => [
        'python' => env('RUNNER_PYTHON', base_path('runners/.venv/bin/python')),
        'module' => 'legacy_runners',
        'workdir' => base_path('runners'),
        'timeout_seconds' => ['interactive' => 25, 'bulk' => 60],
        'memory_mb' => (int) env('RUNNER_MEMORY_MB', 768),
        'max_output_bytes' => (int) env('RUNNER_MAX_OUTPUT_BYTES', 8 * 1024 * 1024),
        'threads' => (int) env('RUNNER_THREADS', 1),
        'lease_seconds' => 60,
        'worker_seconds' => ['interactive' => 55, 'bulk' => 110],
        'max_per_workspace' => (int) env('RUNNER_MAX_PER_WORKSPACE', 2),
        'sandbox' => env('RUNNER_SANDBOX', 'none'), // none|bwrap
    ],

    'notifications' => [
        'driver' => env('NOTIFICATIONS_DRIVER', 'log'), // mcnutt|log|disabled
        'base_url' => 'https://notifications.mcnutt.cloud',
        'api_token' => env('NOTIFICATIONS_API_TOKEN'),
        'from' => env('NOTIFICATIONS_FROM', 'McNutt Legacy <legacy@mcnutt.cloud>'),
        'provider' => env('NOTIFICATIONS_PROVIDER'),
        'timeout' => 10,
    ],

    'openai' => [
        'enabled' => (bool) env('OPENAI_EXTRACTION_ENABLED', false),
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_EXTRACTION_MODEL', 'gpt-5.1-mini'),
        'base_url' => 'https://api.openai.com/v1',
        'timeout' => 45,
    ],

    // Asset valuation engine: AI estimates through AWS Bedrock (instance role; no keys). Off until the role may invoke the
    // model. Only descriptive attributes are sent — never names, serial numbers, plates, locations or owners.
    'asset_valuation' => [
        'ai_enabled' => (bool) env('ASSET_AI_VALUATION_ENABLED', false),
        'region' => env('ASSET_AI_VALUATION_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
        'model' => env('ASSET_AI_VALUATION_MODEL', 'us.anthropic.claude-sonnet-4-5-20250929-v1:0'),
        'refresh_days' => (int) env('ASSET_AI_VALUATION_REFRESH_DAYS', 30),
        'timeout' => 60,
        // A recent appraisal or owner value is not replaced by an AI estimate (the AI one is kept as proposed).
        'respect_manual_days' => 365,
    ],

    // Index futures (pre-open view) and delayed quotes for held tickers on Investments. Fixed host; only ticker symbols are sent.
    'market' => [
        'futures_enabled' => (bool) env('MARKET_FUTURES_ENABLED', true),
        'futures_url' => 'https://query1.finance.yahoo.com/v8/finance/chart/',
        'quotes_enabled' => (bool) env('MARKET_QUOTES_ENABLED', true),
        'quotes_url' => 'https://query1.finance.yahoo.com/v8/finance/spark',
        'news_enabled' => (bool) env('MARKET_NEWS_ENABLED', true),
        'news_url' => 'https://query1.finance.yahoo.com/v1/finance/search',
        // Analyst consensus needs a session cookie and crumb from the same provider.
        'analysts_enabled' => (bool) env('MARKET_ANALYSTS_ENABLED', true),
        'analysts_url' => 'https://query1.finance.yahoo.com/v10/finance/quoteSummary/',
        'session_url' => 'https://fc.yahoo.com',
        'crumb_url' => 'https://query1.finance.yahoo.com/v1/test/getcrumb',
        'timeout' => 4,
        'cache_seconds' => 60,
    ],

    // Public-record and valuation lookups for real property. Hosts are fixed here; nothing user-supplied is fetched.
    'property_lookup' => [
        'enabled' => (bool) env('PROPERTY_LOOKUP_ENABLED', true),
        'timeout' => (int) env('PROPERTY_LOOKUP_TIMEOUT', 8),
        'cache_hours' => 24,
        'census_url' => 'https://geocoding.geo.census.gov/geocoder/geographies/onelineaddress',
        'nj_parcels_url' => 'https://services2.arcgis.com/XVOqAjTOJ5P6ngMu/arcgis/rest/services/Parcels_Composite_NJ_WM/FeatureServer/0/query',
        'nj_search_radius_m' => 120,
        // Licensed valuation feeds (optional). Zillow data is only available through Zillow's Bridge API under agreement.
        'rentcast_api_key' => env('RENTCAST_API_KEY'),
        'rentcast_url' => 'https://api.rentcast.io/v1/avm/value',
        'bridge_token' => env('BRIDGE_ZESTIMATE_TOKEN'),
        'bridge_url' => 'https://api.bridgedataoutput.com/api/v2/zestimates_v2/zestimates',
    ],

    'mcp' => [
        'enabled' => (bool) env('MCP_ENABLED', true),
        'protocol_versions' => ['2025-11-25', '2025-06-18', '2025-03-26'],
        'allowed_origins' => $csv(env('MCP_ALLOWED_ORIGINS', 'https://chatgpt.com,https://chat.openai.com,https://claude.ai,https://claude.com')),
        'access_token_ttl' => 900,
        'refresh_token_ttl' => 60 * 60 * 24 * 30,
        'dynamic_registration' => (bool) env('MCP_DYNAMIC_REGISTRATION', true),
        'allowed_redirect_hosts' => $csv(env('MCP_REDIRECT_HOSTS', 'chatgpt.com,chat.openai.com,claude.ai,claude.com')),
        'max_results' => 50,
    ],

    'integrations' => [
        'timeout' => (int) env('INTEGRATIONS_TIMEOUT', 30),
        'max_response_bytes' => 8 * 1024 * 1024,
    ],

    'features' => [
        'connector_snowball_api' => (bool) env('FEATURE_SNOWBALL_API', false),
        'connector_monarch_api' => (bool) env('FEATURE_MONARCH_API', false),
        'connector_invoices_api' => (bool) env('FEATURE_INVOICES_API', false),
        'connector_property_api' => (bool) env('FEATURE_PROPERTY_API', false),
        'connector_awardwallet_api' => (bool) env('FEATURE_AWARDWALLET_API', true),
        'sms' => false,
        'standalone_entity_returns' => false,
        'chat_attachment_forwarding' => (bool) env('FEATURE_CHAT_ATTACHMENTS', false),
    ],

    'backup_status_file' => env('LEGACY_BACKUP_STATUS_FILE'),
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Key custody. With KMS_SECRETS set, APP_KEY and the vault root key exist only as a KMS-encrypted keyring in the
    // environment, unwrapped at boot by the instance role and cached in memory-backed /run (see App\Support\KeyRing).
    'kms' => [
        'driver' => env('KMS_DRIVER', 'aws'), // aws|local (local = dev/tests only)
        'key_id' => env('KMS_KEY_ID'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        'secrets' => env('KMS_SECRETS'),
        'cache_path' => env('KMS_CACHE_PATH', '/run/mcnutt-legacy/keyring.json'),
        'cache_ttl' => (int) env('KMS_CACHE_TTL', 3600),
        'local_key' => env('KMS_LOCAL_KEY'),
        'timeout' => 5,
    ],

    // Offsite snapshots: hourly encrypted table exports and vault ciphertext in S3 (Object Lock), verified daily and
    // restored into a scratch database weekly. Element and bulk restores read the same snapshots.
    'backup' => [
        'driver' => env('BACKUP_DRIVER', 's3'), // s3|local
        'bucket' => env('BACKUP_S3_BUCKET'),
        'prefix' => trim((string) env('BACKUP_S3_PREFIX', 'mcnutt-legacy'), '/'),
        'kms_key_id' => env('BACKUP_KMS_KEY_ID') ?: env('KMS_KEY_ID'),
        'local_path' => env('BACKUP_LOCAL_PATH', storage_path('app/backups')),
        'exclude_tables' => ['sessions', 'cache', 'cache_locks', 'password_reset_tokens', 'failed_jobs', 'jobs', 'job_batches'],
        'scratch_path' => env('BACKUP_SCRATCH_PATH', env('LEGACY_JOB_DIR', storage_path('app/jobs'))),
    ],

    // Emailed imports: SES receives mail for the domain, stores the raw message in S3 and notifies an SQS queue
    // (via SNS) that `legacy:tick inbound` polls with the instance role. Off until the queue URL is set.
    'inbound' => [
        'driver' => env('INBOUND_MAIL_DRIVER', 's3'), // s3|local (local = dev/tests: raw files under local_path)
        'domain' => env('INBOUND_MAIL_DOMAIN', 'legacy.mcnutt.cloud'),
        'queue_url' => env('INBOUND_MAIL_QUEUE_URL'),
        'bucket' => env('INBOUND_MAIL_BUCKET'),
        'region' => env('INBOUND_MAIL_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
        'local_path' => env('INBOUND_MAIL_LOCAL_PATH', storage_path('app/inbound')),
        'max_attachments' => 25,
    ],
];
