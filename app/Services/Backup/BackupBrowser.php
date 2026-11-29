<?php

namespace App\Services\Backup;

use App\Resources\Registry;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Browse a snapshot like a folder tree: area → record type → records, each marked against the live database as
 * unchanged, changed, deleted or archived since. The per-snapshot index (ids, scope, version, title) is built once
 * from the encrypted snapshot and cached; visibility is applied per member on every request.
 */
final class BackupBrowser
{
    private const STATUSES = ['same', 'changed', 'deleted', 'archived'];

    public function __construct(private readonly AccessContext $ctx, private readonly BackupService $backups = new BackupService) {}

    /** Areas and record types in the snapshot that this member can read, with counts by status. */
    public function tree(string $snapshot): array
    {
        $index = $this->index($snapshot);
        $areas = [];
        foreach ($index as $type => $rows) {
            $def = Registry::get($type);
            $rows = $this->visible($def, $rows);
            if (! $rows) {
                continue;
            }
            $now = $this->current($def, array_keys($rows));
            $counts = array_fill_keys(self::STATUSES, 0);
            foreach ($rows as $id => $r) {
                $counts[self::status($r, $now[$id] ?? null)]++;
            }
            $counts['added'] = $this->addedSince($def, $rows);
            $areas[$def['domain']]['types'][] = ['type' => $type, 'label' => $def['label'], 'total' => count($rows)] + $counts;
        }
        ksort($areas);

        return ['snapshot_id' => $snapshot, 'areas' => array_map(fn ($d, $a) => ['domain' => $d,
            'types' => collect($a['types'])->sortBy('label')->values()->all(),
            'changed' => array_sum(array_column($a['types'], 'changed')), 'deleted' => array_sum(array_column($a['types'], 'deleted'))], array_keys($areas), $areas)];
    }

    /** Records of one type with their status; filter by status and title. */
    public function records(string $snapshot, string $type, ?string $status = null, ?string $q = null, int $page = 1, int $per = 50): array
    {
        $def = Registry::get($type) ?? throw ApiError::notFound();
        $rows = $this->visible($def, $this->index($snapshot)[$type] ?? []);
        $now = $this->current($def, array_keys($rows));
        $out = [];
        foreach ($rows as $id => $r) {
            $s = self::status($r, $now[$id] ?? null);
            if (($status && $status !== 'all' && $s !== $status) || ($q && ! str_contains(mb_strtolower((string) $r['title']), mb_strtolower($q)))) {
                continue;
            }
            $out[] = ['id' => $id, 'title' => $r['title'] ?: $id, 'status' => $s, 'snapshot_updated_at' => $r['updated_at'],
                'current_updated_at' => $now[$id]['updated_at'] ?? null, 'current_title' => $now[$id]['title'] ?? null];
        }
        $rank = ['deleted' => 0, 'changed' => 1, 'archived' => 2, 'same' => 3];
        usort($out, fn ($a, $b) => [$rank[$a['status']], mb_strtolower((string) $a['title'])] <=> [$rank[$b['status']], mb_strtolower((string) $b['title'])]);

        return ['snapshot_id' => $snapshot, 'type' => $type, 'label' => $def['label'], 'total' => count($out), 'page' => $page,
            'records' => array_slice($out, ($page - 1) * $per, $per)];
    }

    /** Restore several records of one type at once (deleted ones come back; with overwrite, changed ones roll back). */
    public function restoreMany(string $snapshot, string $type, array $ids, bool $overwrite): array
    {
        $def = Registry::get($type) ?? throw ApiError::notFound();
        $table = $def['table'] ?? $type;
        $want = array_flip($ids);
        [$m, $dk] = $this->backups->open($snapshot);
        $cols = array_flip(Schema::getColumnListing($table));
        $stats = ['restored' => 0, 'rolled_back' => 0, 'skipped' => 0];
        DB::transaction(function () use ($m, $dk, $table, $def, $want, $cols, $overwrite, $snapshot, $type, &$stats) {
            foreach ($this->backups->rows($m, $dk, $table) as $row) {
                if (! isset($want[$row['id'] ?? '']) || ($row['workspace_id'] ?? null) !== $this->ctx->workspace->id) {
                    continue;
                }
                $now = DB::table($table)->where('id', $row['id'])->first();
                if (! $this->canWrite($def, $row) || ($now && (! $overwrite || ! $this->canWrite($def, (array) $now)))) {
                    $stats['skipped']++;

                    continue;
                }
                $row['edit_version'] = (int) ($now->edit_version ?? $row['edit_version'] ?? 0) + 1;
                $row['updated_by'] = $this->ctx->user->id;
                $row['updated_at'] = now();
                $row = array_intersect_key($row, $cols);
                if ($now) {
                    DB::table($table)->where('id', $row['id'])->update(array_diff_key($row, ['id' => 1, 'workspace_id' => 1]));
                    $stats['rolled_back']++;
                } else {
                    DB::table($table)->insert($row);
                    $stats['restored']++;
                }
                Audit::log('backup.record_restored', $type, $row['id'], ['snapshot' => $snapshot, 'was' => $now ? 'present' : 'deleted', 'bulk' => true], scopeId: $row['scope_id'] ?? null);
            }
        });
        sodium_memzero($dk);
        Cache::forget($this->cacheKey($snapshot));

        return $stats + ['snapshot_id' => $snapshot, 'type' => $type];
    }

    // ------------------------------------------------------------ internals

    /** @return array<string, array<string, array{scope_id: ?string, edit_version: int, updated_at: ?string, archived_at: ?string, title: ?string, domain: ?string}>> */
    private function index(string $snapshot): array
    {
        return Cache::remember($this->cacheKey($snapshot), now()->addHours(6), function () use ($snapshot) {
            [$m, $dk] = $this->backups->open($snapshot);
            $out = [];
            foreach (Registry::all() as $type => $def) {
                $table = $def['table'] ?? $type;
                if (! isset($m['tables'][$table])) {
                    continue;
                }
                $titleField = $def['title'] ?? null;
                $sealed = in_array($titleField, Registry::CONFIDENTIAL[$type] ?? [], true);
                foreach ($this->backups->rows($m, $dk, $table) as $r) {
                    if (($r['workspace_id'] ?? null) !== $this->ctx->workspace->id || ! isset($r['id'])) {
                        continue;
                    }
                    $out[$type][$r['id']] = ['scope_id' => $r['scope_id'] ?? null, 'edit_version' => (int) ($r['edit_version'] ?? 0), 'updated_at' => $r['updated_at'] ?? null,
                        'archived_at' => $r['archived_at'] ?? null, 'domain' => $r['domain'] ?? null,
                        'title' => $titleField && ! $sealed ? mb_substr((string) ($r[$titleField] ?? ''), 0, 120) : null];
                }
            }
            sodium_memzero($dk);

            return $out;
        });
    }

    private function cacheKey(string $snapshot): string
    {
        return 'backup-index:'.$snapshot.':'.$this->ctx->workspace->id;
    }

    private function visible(array $def, array $rows): array
    {
        return array_filter($rows, fn ($r) => $this->can($def, $r, 'read'));
    }

    private function can(array $def, array $r, string $action): bool
    {
        $domain = $def['domain'] === 'dynamic' ? ($r['domain'] ?? null) : $def['domain'];

        return $domain && (($def['unscoped'] ?? false) ? $this->ctx->canAny($domain, $action) : $this->ctx->can($domain, $action, $r['scope_id'] ?? null));
    }

    private function canWrite(array $def, array $r): bool
    {
        return $this->can($def, $r, 'write');
    }

    /** Live rows for these ids: version, archived flag and title. */
    private function current(array $def, array $ids): array
    {
        $table = $def['table'] ?? $def['type'];
        $title = $def['title'] ?? null;
        $have = array_flip(Schema::getColumnListing($table));
        $cols = array_values(array_filter(['id', 'edit_version', 'updated_at', 'archived_at', $title && ! in_array($title, Registry::CONFIDENTIAL[$def['type']] ?? [], true) ? $title : null],
            fn ($c) => $c && isset($have[$c])));
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->get($cols) as $r) {
                $out[$r->id] = ['edit_version' => (int) ($r->edit_version ?? 0), 'updated_at' => isset($r->updated_at) ? (string) $r->updated_at : null, 'archived_at' => $r->archived_at ?? null,
                    'title' => $title && isset($r->{$title}) ? (string) $r->{$title} : null];
            }
        }

        return $out;
    }

    private function addedSince(array $def, array $rows): int
    {
        $table = $def['table'] ?? $def['type'];
        if ($def['domain'] === 'dynamic' || ! Schema::hasColumn($table, 'workspace_id')) {
            return 0;
        }
        $q = DB::table($table)->where('workspace_id', $this->ctx->workspace->id)->whereNotIn('id', array_keys($rows));
        if (! ($def['unscoped'] ?? false)) {
            $q->whereIn('scope_id', $this->ctx->scopeIds($def['domain'], 'read'));
        }

        return Schema::hasColumn($table, 'archived_at') ? $q->whereNull('archived_at')->count() : $q->count();
    }

    private static function status(array $snap, ?array $now): string
    {
        return match (true) {
            $now === null => 'deleted',
            $now['archived_at'] && ! $snap['archived_at'] => 'archived',
            $now['edit_version'] !== $snap['edit_version'] => 'changed',
            default => 'same',
        };
    }
}
