<?php

namespace App\Services\ServerManager;

use App\Services\Backup\BackupService;
use App\Support\Audit;
use App\Support\KeyRing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Server Manager helper contract (manage.mcnutt.cloud/integrate): signed requests only (no shared-token header),
 * gated Ed25519 pairing, and operational metadata only — never financial data, secrets or request bodies.
 */
final class Helper
{
    public const COMMANDS = ['backup.status', 'jobs.status', 'keys.status'];

    private ?array $state = null;

    // ---------------------------------------------------------------- authentication

    public function authenticate(Request $request): bool
    {
        $secret = $this->secret();
        $ts = (string) $request->header('X-Srvmgr-Timestamp', '');
        $nonce = (string) $request->header('X-Srvmgr-Nonce', '');
        $sig = (string) $request->header('X-Srvmgr-Signature', '');
        if ($secret === '' || ! ctype_digit($ts) || ! preg_match('/^[A-Fa-f0-9]{16,128}$/', $nonce) || $sig === '' || abs(time() - (int) $ts) > 300) {
            return false;
        }
        $allowed = (array) config('legacy.srvmgr.allowed_ips');
        if ($allowed && ! in_array($request->ip(), $allowed, true)) {
            return false;
        }
        $canonical = implode("\n", [$ts, $nonce, $request->method(), $request->getPathInfo(), hash('sha256', $request->getContent())]);
        if (! hash_equals('v1='.self::b64(hash_hmac('sha256', $canonical, $secret, true)), $sig)) {
            return false;
        }

        return Cache::add('srvmgr-nonce:'.hash('sha256', $nonce), 1, 600);
    }

    // ---------------------------------------------------------------- actions

    public function health(): array
    {
        $c = $this->components();
        $db = collect($c)->firstWhere('id', 'database')['status'] === 'ok';
        $bad = collect($c)->contains(fn ($x) => in_array($x['status'], ['degraded', 'down'], true));

        return ['status' => $db && ! $bad ? 'ok' : 'degraded', 'db' => $db, 'time' => now()->toIso8601String(),
            'release' => (string) config('legacy.release'), 'maintenance' => app()->isDownForMaintenance()];
    }

    public function stats(): array
    {
        return [
            'users' => DB::table('users')->whereNull('disabled_at')->count(),
            'active_users_30d' => DB::table('users')->where('last_login_at', '>=', now()->subDays(30))->count(),
            'workspaces' => DB::table('workspaces')->count(),
            'sessions' => DB::table('sessions')->where('last_activity', '>=', now()->subHour()->timestamp)->count(),
            'documents' => DB::table('documents')->count(),
            'jobs_24h' => DB::table('compute_jobs')->where('created_at', '>=', now()->subDay())->count(),
            'jobs_failed_24h' => DB::table('compute_jobs')->where('status', 'failed')->where('updated_at', '>=', now()->subDay())->count(),
            'backups_24h' => DB::table('backup_runs')->where('status', 'ok')->where('started_at', '>=', now()->subDay())->count(),
        ];
    }

    public function components(): array
    {
        $out = [];
        try {
            DB::select('select 1');
            $out[] = ['id' => 'database', 'name' => 'Database', 'kind' => 'datastore', 'status' => 'ok', 'summary' => 'MySQL reachable'];
        } catch (\Throwable) {
            return [['id' => 'database', 'name' => 'Database', 'kind' => 'datastore', 'status' => 'down', 'summary' => 'Unreachable']];
        }

        $hb = DB::table('cache')->where('key', 'like', '%worker-heartbeat%')->max('expiration');
        $queued = DB::table('compute_jobs')->whereIn('status', ['queued', 'retryable'])->count();
        $failed = DB::table('compute_jobs')->where('status', 'failed')->where('updated_at', '>=', now()->subDay())->count();
        $out[] = ['id' => 'worker', 'name' => 'Job worker (cron)', 'kind' => 'worker', 'status' => $hb && $hb > time() - 300 ? 'ok' : 'degraded',
            'summary' => "{$queued} queued · {$failed} failed in 24h", 'metrics' => ['queued' => $queued, 'failed_24h' => $failed], 'commands' => ['jobs.status']];

        $py = (string) config('legacy.runner.python');
        $out[] = ['id' => 'runner', 'name' => 'Python calculators', 'kind' => 'process', 'status' => is_file(dirname($py, 2).'/pyvenv.cfg') ? 'ok' : 'down'];

        $vault = (string) config('legacy.vault.root');
        $out[] = ['id' => 'vault', 'name' => 'Document vault', 'kind' => 'datastore',
            'status' => is_dir($vault) && is_writable($vault) && strlen((string) base64_decode((string) config('legacy.vault.root_key'), true)) === 32 ? 'ok' : 'down',
            'summary' => config('legacy.vault.require_scan') ? 'Malware scan required' : 'Malware scan not enforced'];

        $mode = KeyRing::mode();
        $out[] = ['id' => 'keys', 'name' => 'Key custody', 'kind' => 'service', 'status' => $mode === 'kms' ? 'ok' : 'warning',
            'summary' => $mode === 'kms' ? 'Keys sealed with AWS KMS' : 'Keys in environment file', 'commands' => ['keys.status']];

        if (BackupService::configured()) {
            $last = DB::table('backup_runs')->where('status', 'ok')->orderByDesc('started_at')->first();
            $ver = DB::table('backup_runs')->whereNotNull('verified_at')->orderByDesc('verified_at')->first();
            $age = $last ? (int) round((time() - strtotime((string) $last->started_at)) / 60) : null;
            $status = $age !== null && $age <= 130 ? 'ok' : 'degraded';
            if ($ver && $ver->verify_status !== 'ok') {
                $status = 'degraded';
            }
            $out[] = ['id' => 'backups', 'name' => 'S3 snapshots', 'kind' => 'job', 'status' => $status,
                'summary' => $last ? "Last snapshot {$age} min ago".($ver ? ' · verify '.$ver->verify_status : '') : 'No snapshot yet',
                'metrics' => ['last_age_min' => $age, 'last_rows' => $last ? (int) $last->rows : 0, 'last_bytes' => $last ? (int) $last->bytes : 0],
                'commands' => ['backup.status']];
        } else {
            $out[] = ['id' => 'backups', 'name' => 'S3 snapshots', 'kind' => 'job', 'status' => 'unknown', 'summary' => 'Not configured'];
        }

        $amr = (array) config('legacy.auth.required_amr');
        $out[] = ['id' => 'signin', 'name' => 'McNutt Cloud sign-in', 'kind' => 'integration',
            'status' => config('legacy.auth.app_id') && config('legacy.auth.app_secret') ? 'ok' : 'down',
            'summary' => $amr ? 'Requires '.implode(' + ', $amr) : 'No sign-in method enforced'];

        return $out;
    }

    public function commands(): array
    {
        return [
            ['key' => 'backup.status', 'name' => 'Backup status', 'description' => 'Recent snapshots, verification and restore drill results', 'component' => 'backups', 'dangerous' => false],
            ['key' => 'jobs.status', 'name' => 'Job queue', 'description' => 'Compute job counts by status and type (last 24h)', 'component' => 'worker', 'dangerous' => false],
            ['key' => 'keys.status', 'name' => 'Key custody', 'description' => 'Key mode and confidential fields still waiting to be sealed', 'component' => 'keys', 'dangerous' => false],
        ];
    }

    public function command(string $key): ?string
    {
        return match ($key) {
            'backup.status' => DB::table('backup_runs')->orderByDesc('started_at')->limit(8)->get()
                ->map(fn ($r) => sprintf('%s  %-7s %-6s %s rows  verify:%s  drill:%s', $r->snapshot_id, $r->kind, $r->status, number_format((int) $r->rows),
                    $r->verify_status ?? '-', $r->drill_status ?? '-'))->implode("\n") ?: 'No snapshots yet.',
            'jobs.status' => DB::table('compute_jobs')->where('created_at', '>=', now()->subDay())->selectRaw('type, status, count(*) n')
                ->groupBy('type', 'status')->orderBy('type')->get()->map(fn ($r) => sprintf('%-32s %-10s %d', $r->type, $r->status, $r->n))->implode("\n") ?: 'No jobs in the last 24 hours.',
            'keys.status' => 'mode: '.KeyRing::mode()."\nrequired sign-in methods: ".(implode(',', (array) config('legacy.auth.required_amr')) ?: 'none'),
            default => null,
        };
    }

    public function maintenance(bool $on): bool
    {
        Artisan::call($on ? 'down' : 'up', $on ? ['--retry' => 60] : []);
        Audit::log($on ? 'srvmgr.maintenance.on' : 'srvmgr.maintenance.off');

        return app()->isDownForMaintenance();
    }

    // ---------------------------------------------------------------- pairing

    public function isPaired(): bool
    {
        return ! empty($this->state()['paired_at']);
    }

    /** Verify a manager-signed unlock token offline and remember its jti. */
    public function unlock(string $token): bool
    {
        $doc = self::verifyToken($token, (string) config('legacy.srvmgr.manager_pubkey'));
        if (! $doc || ($doc['typ'] ?? '') !== 'unlock' || empty($doc['jti']) || (int) ($doc['exp'] ?? 0) < time() || $this->isPaired()) {
            return false;
        }
        $this->save(['unlock_jti' => (string) $doc['jti'], 'unlocked_at' => time(),
            'challenge' => implode('-', str_split(strtoupper(bin2hex(random_bytes(8))), 4)), 'challenge_exp' => time() + 900]);
        Audit::log('srvmgr.pairing.unlocked');

        return true;
    }

    /** The app-signed enrollment payload shown once after unlocking. */
    public function enrollmentPayload(string $helperUrl): string
    {
        $s = $this->state();
        $kp = $this->keypair();
        $json = json_encode(['v' => 2, 'typ' => 'enroll', 'url' => $helperUrl, 'host' => (string) parse_url($helperUrl, PHP_URL_HOST),
            'challenge' => $s['challenge'], 'jti' => $s['unlock_jti'], 'app_pub' => self::b64(sodium_crypto_sign_publickey($kp)),
            'iat' => time(), 'exp' => (int) $s['challenge_exp']], JSON_UNESCAPED_SLASHES);

        return self::b64($json).'.'.self::b64(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($kp)));
    }

    /** @return array{0:int,1:array} HTTP status and reply data */
    public function enroll(array $req): array
    {
        $s = $this->state();
        if (! empty($s['paired_at'])) {
            return [409, ['error' => 'already paired']];
        }
        $challenge = (string) ($s['challenge'] ?? '');
        if ($challenge === '' || ! hash_equals($challenge, (string) ($req['challenge'] ?? ''))) {
            return [403, ['error' => 'invalid challenge']];
        }
        if ((int) ($s['challenge_exp'] ?? 0) < time()) {
            return [403, ['error' => 'challenge expired']];
        }
        $claim = self::verifyToken((string) ($req['claim'] ?? ''), (string) config('legacy.srvmgr.manager_pubkey'));
        if (! $claim || ($claim['typ'] ?? '') !== 'claim' || (int) ($claim['exp'] ?? 0) < time()
            || ! hash_equals((string) $s['unlock_jti'], (string) ($claim['jti'] ?? '')) || ! hash_equals($challenge, (string) ($claim['challenge'] ?? ''))) {
            return [403, ['error' => 'a valid manager-signed claim is required']];
        }
        $this->save(['paired_at' => now()->toIso8601String(), 'challenge' => null, 'challenge_exp' => null]);
        Audit::log('srvmgr.pairing.completed');

        return [200, ['secret' => $this->secret(), 'host' => (string) parse_url((string) config('app.url'), PHP_URL_HOST), 'paired' => true]];
    }

    // ---------------------------------------------------------------- state

    /** SRVMGR_HELPER_TOKEN wins; otherwise a generated secret kept encrypted (APP_KEY, KMS-held) outside the web root. */
    public function secret(): string
    {
        $env = (string) config('legacy.srvmgr.helper_token');
        if ($env !== '') {
            return $env;
        }
        $s = $this->state();
        if (empty($s['secret'])) {
            $this->save(['secret' => Crypt::encryptString(bin2hex(random_bytes(32)))]);
            $s = $this->state();
        }

        return Crypt::decryptString($s['secret']);
    }

    private function keypair(): string
    {
        $s = $this->state();
        if (empty($s['keypair'])) {
            $this->save(['keypair' => Crypt::encryptString(self::b64(sodium_crypto_sign_keypair()))]);
            $s = $this->state();
        }

        return self::unb64(Crypt::decryptString($s['keypair']));
    }

    private function path(): string
    {
        return (string) config('legacy.srvmgr.state_path');
    }

    private function state(): array
    {
        if ($this->state === null) {
            $raw = is_file($this->path()) ? file_get_contents($this->path()) : '';
            $this->state = is_array($d = json_decode((string) $raw, true)) ? $d : [];
        }

        return $this->state;
    }

    private function save(array $changes): void
    {
        $this->state = array_merge($this->state(), $changes);
        if (! is_dir($dir = dirname($this->path()))) {
            mkdir($dir, 0700, true);
        }
        $tmp = $this->path().'.'.bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($this->state), LOCK_EX);
        chmod($tmp, 0600);
        rename($tmp, $this->path());
    }

    public static function verifyToken(string $token, string $pubB64): ?array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $pubB64 === '') {
            return null;
        }
        [$json, $sig, $pub] = [self::unb64($parts[0]), self::unb64($parts[1]), self::unb64($pubB64)];
        if ($json === '' || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        try {
            if (! sodium_crypto_sign_verify_detached($sig, $json, $pub)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return is_array($d = json_decode($json, true)) ? $d : null;
    }

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $enc): string
    {
        return (string) base64_decode(strtr(trim($enc), '-_', '+/'), true);
    }
}
