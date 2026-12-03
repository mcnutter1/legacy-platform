<?php

namespace App\Services\Backup;

use App\Support\Confidential;
use App\Support\KeyRing;
use App\Support\Kms\Kms;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Offsite snapshots. Each run exports every table as gzipped JSON lines inside one consistent read, encrypts each file
 * with a per-snapshot data key from KMS (XChaCha20-Poly1305 secretstream; the key is stored only KMS-wrapped in the
 * manifest), uploads them with S3 SSE-KMS under Object Lock, and copies new vault ciphertext. Confidential columns are
 * exported still sealed. The manifest carries the KMS-wrapped keyring so a rebuild needs only the AWS account.
 */
final class BackupService
{
    public const FORMAT = 'mcnutt-legacy-snapshot/1';

    public const KINDS = ['hourly', 'daily', 'monthly'];

    private ?BackupStore $store;

    private ?Kms $kms;

    public function __construct(?BackupStore $store = null, ?Kms $kms = null)
    {
        $this->store = $store;
        $this->kms = $kms;
    }

    public static function configured(): bool
    {
        return config('legacy.backup.driver') === 'local' || (string) config('legacy.backup.bucket') !== '';
    }

    public function store(): BackupStore
    {
        return $this->store ??= BackupStore::make();
    }

    public function kms(): Kms
    {
        return $this->kms ??= KeyRing::kms();
    }

    /** Take a snapshot. Kind defaults by the UTC clock: 02:xx is the daily (on the 1st, the monthly); otherwise hourly. */
    public function run(?string $kind = null): array
    {
        $now = now()->utc();
        $kind ??= $now->hour === 2 ? ($now->day === 1 ? 'monthly' : 'daily') : 'hourly';
        $id = $now->format('Ymd\THisv\Z');
        $runId = (string) Str::ulid();
        DB::table('backup_runs')->insert(['id' => $runId, 'snapshot_id' => $id, 'kind' => $kind, 'status' => 'running', 'store' => $this->store()->describe(),
            'release' => config('legacy.release'), 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $dir = $this->scratch();
        [$dk, $dkBlob] = $this->kms()->dataKey($this->context($id));
        try {
            $tables = $this->exportTables($id, $kind, $dir, $dk);
            $vault = $this->syncVault();
            $vault['media'] = $this->syncMedia();
            $manifest = ['format' => self::FORMAT, 'id' => $id, 'kind' => $kind, 'created_at' => $now->toIso8601String(), 'release' => config('legacy.release'),
                'driver' => DB::getDriverName(), 'key' => ['kms' => $this->kms()->describe(), 'data_key' => $dkBlob], 'keyring' => config('legacy.kms.secrets') ?: null,
                'migrations' => Schema::hasTable('migrations') ? DB::table('migrations')->orderBy('id')->pluck('migration')->all() : [],
                'tables' => $tables, 'vault' => $vault];
            $manifest['mac'] = hash_hmac('sha256', self::canonical($manifest), $dk);
            $this->store()->putString($this->prefix($kind, $id).'manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $stats = ['status' => 'ok', 'tables' => count($tables), 'rows' => array_sum(array_column($tables, 'rows')), 'bytes' => array_sum(array_column($tables, 'bytes')),
                'vault_new' => $vault['new'], 'vault_total' => $vault['objects'], 'vault_bytes' => $vault['bytes'], 'finished_at' => now(), 'updated_at' => now()];
            DB::table('backup_runs')->where('id', $runId)->update($stats);

            return ['snapshot_id' => $id, 'kind' => $kind] + $stats;
        } catch (Throwable $e) {
            DB::table('backup_runs')->where('id', $runId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now(), 'updated_at' => now()]);
            throw $e;
        } finally {
            sodium_memzero($dk);
            File::deleteDirectory($dir);
        }
    }

    /** Tables in one consistent read; each file encrypted under the snapshot key with the table bound as associated data. */
    private function exportTables(string $id, string $kind, string $dir, string $dk): array
    {
        $out = [];
        $mysql = DB::getDriverName() === 'mysql';
        $mysql ? DB::unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT') : DB::beginTransaction();
        try {
            foreach ($this->tables() as $t) {
                $plain = "{$dir}/{$t}.jsonl.gz";
                $gz = gzopen($plain, 'wb6');
                $n = 0;
                $rows = Schema::hasColumn($t, 'id') ? DB::table($t)->lazyById(1000, 'id') : DB::table($t)->cursor();
                foreach ($rows as $row) {
                    gzwrite($gz, json_encode(self::encodeRow((array) $row), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
                    $n++;
                }
                gzclose($gz);
                $enc = "{$dir}/{$t}.enc";
                BackupCrypto::encryptFile($plain, $enc, $dk, "{$id}/{$t}");
                @unlink($plain);
                $key = $this->prefix($kind, $id)."tables/{$t}.jsonl.gz.enc";
                $this->store()->put($key, $enc);
                $out[$t] = ['rows' => $n, 'bytes' => filesize($enc), 'sha256' => hash_file('sha256', $enc), 'key' => $key];
                @unlink($enc);
            }
        } finally {
            $mysql ? DB::unprepared('COMMIT') : DB::commit();
        }

        return $out;
    }

    /** Vault files are immutable ciphertext; copy the ones not yet offsite (skipping any still being written). */
    public function syncVault(): array
    {
        $root = rtrim((string) config('legacy.vault.root'), '/');
        $remote = [];
        foreach ($this->store()->keys('vault/') as $k) {
            $remote[substr($k, 6)] = true;
        }
        $new = 0;
        $total = 0;
        $bytes = 0;
        if (is_dir($root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (! $f->isFile()) {
                    continue;
                }
                $rel = substr((string) $f->getPathname(), strlen($root) + 1);
                $total++;
                $bytes += (int) $f->getSize();
                if (! isset($remote[$rel]) && $f->getMTime() < time() - 60) {
                    $this->store()->put('vault/'.$rel, (string) $f->getPathname());
                    $new++;
                }
            }
        }

        return ['objects' => $total, 'new' => $new, 'bytes' => $bytes];
    }

    /** Logos and photos (re-encoded, content-addressed, immutable) copied like vault files; owners' uploads can't be re-fetched. */
    public function syncMedia(): array
    {
        $root = rtrim((string) config('legacy.media.root'), '/');
        $remote = [];
        foreach ($this->store()->keys('media/') as $k) {
            $remote[substr($k, 6)] = true;
        }
        $new = 0;
        $total = 0;
        if (is_dir($root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (! $f->isFile()) {
                    continue;
                }
                $rel = substr((string) $f->getPathname(), strlen($root) + 1);
                $total++;
                if (! isset($remote[$rel])) {
                    $this->store()->put('media/'.$rel, (string) $f->getPathname());
                    $new++;
                }
            }
        }

        return ['objects' => $total, 'new' => $new];
    }

    public function tables(): array
    {
        $skip = array_merge((array) config('legacy.backup.exclude_tables'), ['backup_runs']);

        $schema = DB::getDriverName() === 'sqlite' ? 'main' : DB::getDatabaseName();

        return collect(Schema::getTables($schema))->pluck('name')->reject(fn ($t) => in_array($t, $skip, true) || str_starts_with($t, 'sqlite_'))->sort()->values()->all();
    }

    // ------------------------------------------------------------ reading snapshots

    public function manifestKey(string $id): string
    {
        $kind = DB::table('backup_runs')->where('snapshot_id', $id)->value('kind');
        foreach ($kind ? [$kind] : self::KINDS as $k) {
            if ($this->store()->exists($this->prefix($k, $id).'manifest.json')) {
                return $this->prefix($k, $id).'manifest.json';
            }
        }
        throw new RuntimeException("Snapshot {$id} not found in ".$this->store()->describe());
    }

    /** The manifest with its data key unwrapped; the MAC proves it was written by us and not altered. */
    public function open(string $id): array
    {
        $m = json_decode($this->store()->getString($this->manifestKey($id)), true);
        if (($m['format'] ?? '') !== self::FORMAT) {
            throw new RuntimeException('Unknown snapshot format');
        }
        $dk = $this->kms()->decrypt($m['key']['data_key'], $this->context($m['id']));
        $mac = $m['mac'] ?? '';
        unset($m['mac']);
        if (! hash_equals(hash_hmac('sha256', self::canonical($m), $dk), $mac)) {
            throw new RuntimeException('Snapshot manifest failed its integrity check');
        }

        return [$m, $dk];
    }

    /** Stream one table's rows from a snapshot. @return \Generator<array> */
    public function rows(array $manifest, string $dk, string $table): \Generator
    {
        $t = $manifest['tables'][$table] ?? null;
        if (! $t) {
            return;
        }
        $dir = $this->scratch();
        try {
            $this->store()->get($t['key'], "{$dir}/t.enc");
            if (! hash_equals($t['sha256'], hash_file('sha256', "{$dir}/t.enc"))) {
                throw new RuntimeException("Snapshot file for {$table} failed its checksum");
            }
            BackupCrypto::decryptFile("{$dir}/t.enc", "{$dir}/t.gz", $dk, "{$manifest['id']}/{$table}");
            @unlink("{$dir}/t.enc");
            $gz = gzopen("{$dir}/t.gz", 'rb');
            while (($line = gzgets($gz)) !== false) {
                if (trim($line) !== '') {
                    yield self::decodeRow(json_decode($line, true));
                }
            }
            gzclose($gz);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /** Snapshots known to this database, newest first; with $fromStore, read the bucket instead (disaster recovery). */
    public function snapshots(bool $fromStore = false, int $limit = 200): array
    {
        if (! $fromStore) {
            return DB::table('backup_runs')->orderByDesc('started_at')->limit($limit)->get()->map(fn ($r) => (array) $r)->all();
        }
        $out = [];
        foreach ($this->store()->keys('snapshots/') as $k) {
            if (preg_match('#^snapshots/(hourly|daily|monthly)/([0-9TZ]+)/manifest\.json$#', $k, $m)) {
                $out[] = ['snapshot_id' => $m[2], 'kind' => $m[1]];
            }
        }
        usort($out, fn ($a, $b) => strcmp($b['snapshot_id'], $a['snapshot_id']));

        return array_slice($out, 0, $limit);
    }

    // ------------------------------------------------------------ checks

    /**
     * Daily check of a snapshot as it sits offsite: manifest MAC, every table's checksum, decryption and row count,
     * every vault file the snapshot's documents reference, one vault file decrypted end to end, and sealed fields
     * opening with the current keys.
     */
    public function verify(?string $id = null): array
    {
        $id ??= DB::table('backup_runs')->where('status', 'ok')->orderByDesc('started_at')->value('snapshot_id') ?? throw new RuntimeException('No snapshot to verify');
        $detail = ['tables' => 0, 'rows' => 0, 'problems' => []];
        try {
            [$m, $dk] = $this->open($id);
            $versions = [];
            $sealed = [];
            foreach ($m['tables'] as $table => $t) {
                $n = 0;
                foreach ($this->rows($m, $dk, $table) as $row) {
                    $n++;
                    if ($table === 'document_versions' && ! empty($row['storage_path'])) {
                        $versions[] = $row;
                    }
                    if (count($sealed) < 5) {
                        foreach ($row as $v) {
                            if (is_string($v) && Confidential::isSealed($v)) {
                                $sealed[] = $v;
                                break;
                            }
                        }
                    }
                }
                $detail['tables']++;
                $detail['rows'] += $n;
                if ($n !== (int) $t['rows']) {
                    $detail['problems'][] = "{$table}: {$n} rows, manifest says {$t['rows']}";
                }
            }
            $remote = [];
            foreach ($this->store()->keys('vault/') as $k) {
                $remote[substr($k, 6)] = true;
            }
            $missing = array_values(array_filter($versions, fn ($v) => ! isset($remote[$v['storage_path']])));
            foreach (array_slice($missing, 0, 20) as $v) {
                $detail['problems'][] = "vault file missing offsite: {$v['storage_path']}";
            }
            $detail['vault_checked'] = count($versions);
            if ($versions && ! $missing) {
                $detail['vault_decrypted'] = $this->decryptVaultSample($versions[array_rand($versions)]);
            }
            foreach ($sealed as $v) {
                try {
                    Crypt::decryptString($v);
                } catch (Throwable) {
                    $detail['problems'][] = 'a sealed field does not open with the current keys';
                    break;
                }
            }
            $detail['sealed_checked'] = count($sealed);
            sodium_memzero($dk);
        } catch (Throwable $e) {
            $detail['problems'][] = $e->getMessage();
        }
        $status = $detail['problems'] ? 'failed' : 'ok';
        DB::table('backup_runs')->where('snapshot_id', $id)->update(['verify_status' => $status, 'verified_at' => now(), 'verify_detail' => json_encode($detail), 'updated_at' => now()]);

        return ['snapshot_id' => $id, 'status' => $status] + $detail;
    }

    /** Download one vault object into a scratch vault and decrypt it with the snapshot's own key material. */
    private function decryptVaultSample(array $version): bool
    {
        $dir = $this->scratch();
        $old = config('legacy.vault.root');
        try {
            File::ensureDirectoryExists(dirname("{$dir}/{$version['storage_path']}"), 0700);
            $this->store()->get('vault/'.$version['storage_path'], "{$dir}/{$version['storage_path']}");
            config(['legacy.vault.root' => $dir]);
            app(\App\Services\VaultService::class)->decrypt((object) $version);

            return true;
        } finally {
            config(['legacy.vault.root' => $old]);
            File::deleteDirectory($dir);
        }
    }

    /**
     * Weekly drill: rebuild a snapshot from scratch into a throwaway SQLite database (current migrations, then every
     * row), and check counts and integrity invariants. Production is never touched.
     */
    public function drill(?string $id = null): array
    {
        $id ??= DB::table('backup_runs')->where('status', 'ok')->orderByDesc('started_at')->value('snapshot_id') ?? throw new RuntimeException('No snapshot to drill');
        $dir = $this->scratch();
        $db = "{$dir}/drill.sqlite";
        touch($db);
        config(['database.connections.restore_drill' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge('restore_drill');
        $detail = ['problems' => []];
        try {
            Artisan::call('migrate', ['--database' => 'restore_drill', '--force' => true]);
            $res = (new RestoreService($this))->restoreTables($id, null, 'restore_drill', 'missing');
            $detail += $res;
            [$m] = $this->open($id);
            foreach ($m['tables'] as $table => $t) {
                if (Schema::connection('restore_drill')->hasTable($table) && ($n = DB::connection('restore_drill')->table($table)->count()) !== (int) $t['rows']) {
                    $detail['problems'][] = "{$table}: restored {$n} of {$t['rows']} rows";
                }
            }
            $c = DB::connection('restore_drill');
            if (Schema::connection('restore_drill')->hasTable('document_versions')) {
                $orphans = $c->table('document_versions as v')->leftJoin('documents as d', 'd.id', '=', 'v.document_id')->whereNull('d.id')->count();
                $orphans && $detail['problems'][] = "{$orphans} document versions without a document";
            }
            if (Schema::connection('restore_drill')->hasTable('journal_lines')) {
                $unbalanced = $c->table('journal_lines')->select('entry_id')->groupBy('entry_id')->havingRaw('SUM(functional_debit) <> SUM(functional_credit)')->get()->count();
                $unbalanced && $detail['problems'][] = "{$unbalanced} journal entries out of balance";
            }
        } catch (Throwable $e) {
            $detail['problems'][] = $e->getMessage();
        } finally {
            DB::purge('restore_drill');
            File::deleteDirectory($dir);
        }
        $status = $detail['problems'] ? 'failed' : 'ok';
        DB::table('backup_runs')->where('snapshot_id', $id)->update(['drill_status' => $status, 'drilled_at' => now(), 'drill_detail' => json_encode($detail), 'updated_at' => now()]);

        return ['snapshot_id' => $id, 'status' => $status] + $detail;
    }

    // ------------------------------------------------------------ helpers

    public function context(string $id): array
    {
        return ['app' => 'mcnutt-legacy', 'purpose' => 'backup', 'snapshot' => $id];
    }

    public function prefix(string $kind, string $id): string
    {
        return "snapshots/{$kind}/{$id}/";
    }

    public function scratch(): string
    {
        $dir = rtrim((string) config('legacy.backup.scratch_path'), '/').'/backup-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($dir, 0700);
        chmod($dir, 0700);

        return $dir;
    }

    public static function canonical(array $m): string
    {
        ksort($m);

        return json_encode($m, JSON_UNESCAPED_SLASHES);
    }

    /** Binary values (not valid UTF-8) travel as base64 so JSON stays lossless. */
    public static function encodeRow(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
                $row[$k] = ['__b64' => base64_encode($v)];
            }
        }

        return $row;
    }

    public static function decodeRow(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_array($v) && isset($v['__b64'])) {
                $row[$k] = base64_decode($v['__b64']);
            }
        }

        return $row;
    }
}
