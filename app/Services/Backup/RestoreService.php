<?php

namespace App\Services\Backup;

use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Restores from offsite snapshots.
 *  - Element: one record (and optionally its missing child records), previewed against the live row, applied by a
 *    member who can write it; vault files it needs come back too.
 *  - Bulk: tables, a workspace or everything, either filling in what is missing or overwriting rows with the snapshot.
 */
final class RestoreService
{
    public function __construct(private readonly BackupService $backups) {}

    /**
     * Copy snapshot rows into a connection. mode 'missing' inserts rows that aren't there (deleted records, empty
     * database); 'overwrite' also replaces existing rows with their snapshot version. Rows newer than the snapshot stay.
     */
    public function restoreTables(string $snapshot, ?array $tables, ?string $conn = null, string $mode = 'missing', ?string $workspaceId = null, bool $dryRun = false): array
    {
        if (! in_array($mode, ['missing', 'overwrite'], true)) {
            throw new RuntimeException('Mode must be missing or overwrite.');
        }
        $conn ??= DB::getDefaultConnection();
        [$m, $dk] = $this->backups->open($snapshot);
        $schema = Schema::connection($conn);
        $db = DB::connection($conn);
        $stats = ['inserted' => 0, 'updated' => 0, 'skipped_tables' => []];
        $schema->disableForeignKeyConstraints();
        try {
            foreach (array_keys($m['tables']) as $table) {
                if ($tables !== null && ! in_array($table, $tables, true)) {
                    continue;
                }
                if (! $schema->hasTable($table)) {
                    $stats['skipped_tables'][] = $table;

                    continue;
                }
                $cols = array_flip($schema->getColumnListing($table));
                if ($workspaceId !== null && ! isset($cols['workspace_id'])) {
                    continue;
                }
                $hasId = isset($cols['id']);
                $batch = [];
                $flush = function () use (&$batch, $db, $table, $mode, $hasId, $dryRun, &$stats) {
                    if (! $batch) {
                        return;
                    }
                    if ($hasId) {
                        $existing = $db->table($table)->whereIn('id', array_column($batch, 'id'))->pluck('id')->flip();
                        $new = array_values(array_filter($batch, fn ($r) => ! isset($existing[$r['id']])));
                        $old = $mode === 'overwrite' ? array_values(array_filter($batch, fn ($r) => isset($existing[$r['id']]))) : [];
                    } else {
                        [$new, $old] = [$batch, []];
                    }
                    if (! $dryRun) {
                        $new && $db->table($table)->insertOrIgnore($new);
                        foreach ($old as $r) {
                            $db->table($table)->where('id', $r['id'])->update(array_diff_key($r, ['id' => 1]));
                        }
                    }
                    $stats['inserted'] += count($new);
                    $stats['updated'] += count($old);
                    $batch = [];
                };
                $db->transaction(function () use ($m, $dk, $table, $cols, $workspaceId, &$batch, $flush) {
                    foreach ($this->backups->rows($m, $dk, $table) as $row) {
                        if ($workspaceId !== null && ($row['workspace_id'] ?? null) !== $workspaceId) {
                            continue;
                        }
                        $batch[] = array_intersect_key($row, $cols);
                        if (count($batch) >= 250) {
                            $flush();
                        }
                    }
                    $flush();
                });
            }
        } finally {
            $schema->enableForeignKeyConstraints();
            sodium_memzero($dk);
        }

        return $stats;
    }

    /** Copy vault ciphertext back from the snapshot store: every missing file, or only the given paths. */
    public function restoreVault(?array $paths = null): int
    {
        $root = rtrim((string) config('legacy.vault.root'), '/');
        $n = 0;
        $keys = $paths !== null ? array_map(fn ($p) => 'vault/'.$p, $paths) : $this->backups->store()->keys('vault/');
        foreach ($keys as $k) {
            $rel = substr($k, 6);
            if (str_contains($rel, '..') || is_file("{$root}/{$rel}")) {
                continue;
            }
            File::ensureDirectoryExists(dirname("{$root}/{$rel}"), 0700);
            $this->backups->store()->get($k, "{$root}/{$rel}");
            chmod("{$root}/{$rel}", 0600);
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------ element restore (in-app)

    /** The record as it was in the snapshot next to how it is now, both shown the way the app shows records. */
    public function preview(AccessContext $ctx, string $snapshot, string $type, string $id, bool $children = false): array
    {
        [$def, $table, $old, $now] = $this->locate($ctx, $snapshot, $type, $id);
        $rs = new ResourceService($ctx);
        $present = fn (?array $row) => $row ? $rs->present($def, $rs->model($def)->newFromBuilder($row)) : null;
        $snap = $present($old);
        $live = $present($now);
        $changed = $snap && $live ? array_keys(array_filter($def['fields'], fn ($s, $f) => ($snap[$f] ?? null) != ($live[$f] ?? null), ARRAY_FILTER_USE_BOTH)) : null;

        return ['snapshot_id' => $snapshot, 'type' => $type, 'id' => $id, 'title' => $snap['_title'] ?? null, 'snapshot' => $snap, 'current' => $live,
            'state' => $live === null ? 'deleted' : (($now['archived_at'] ?? null) ? 'archived' : 'present'), 'changed_fields' => $changed,
            'children' => $children ? $this->childCounts($snapshot, $type, $id, $ctx) : []];
    }

    /** Put the snapshot version back (new edit version, audited), plus any of its child records that are gone. */
    public function restore(AccessContext $ctx, string $snapshot, string $type, string $id, bool $children = false): array
    {
        [$def, $table, $old, $now] = $this->locate($ctx, $snapshot, $type, $id);
        $res = DB::transaction(function () use ($ctx, $snapshot, $type, $id, $children, $def, $table, $old, $now) {
            $row = $old;
            $row['edit_version'] = (int) ($now['edit_version'] ?? $old['edit_version'] ?? 0) + 1;
            $row['updated_by'] = $ctx->user->id;
            $row['updated_at'] = now();
            $cols = array_flip(Schema::getColumnListing($table));
            $row = array_intersect_key($row, $cols);
            $now ? DB::table($table)->where('id', $id)->update(array_diff_key($row, ['id' => 1, 'workspace_id' => 1])) : DB::table($table)->insert($row);
            $restoredChildren = $children ? $this->restoreChildren($ctx, $snapshot, $type, $id) : 0;
            Audit::log('backup.record_restored', $type, $id, ['snapshot' => $snapshot, 'was' => $now ? 'present' : 'deleted', 'children' => $restoredChildren], scopeId: $row['scope_id'] ?? null);

            return ['restored' => true, 'children' => $restoredChildren];
        });
        if ($type === 'documents') {
            $paths = DB::table('document_versions')->where('document_id', $id)->whereNotNull('storage_path')->pluck('storage_path')->all();
            $res['vault_files'] = $this->restoreVault($paths);
        }

        return $res + ['snapshot_id' => $snapshot, 'type' => $type, 'id' => $id];
    }

    private function locate(AccessContext $ctx, string $snapshot, string $type, string $id): array
    {
        $def = Registry::get($type) ?? throw ApiError::notFound("Unknown resource type '{$type}'.");
        $table = $def['table'] ?? $type;
        [$m, $dk] = $this->backups->open($snapshot);
        $old = null;
        foreach ($this->backups->rows($m, $dk, $table) as $row) {
            if (($row['id'] ?? null) === $id) {
                $old = $row;
                break;
            }
        }
        sodium_memzero($dk);
        // Not in this workspace, or not something this member could write, reads as not found.
        if (! $old || ($old['workspace_id'] ?? null) !== $ctx->workspace->id || ! $this->canWrite($ctx, $def, $old)) {
            throw ApiError::notFound();
        }
        $now = DB::table($table)->where('id', $id)->first();
        $now = $now ? (array) $now : null;
        if ($now && ! $this->canWrite($ctx, $def, $now)) {
            throw ApiError::notFound();
        }

        return [$def, $table, $old, $now];
    }

    private function canWrite(AccessContext $ctx, array $def, array $row): bool
    {
        $domain = $def['domain'] === 'dynamic' ? ($row['domain'] ?? null) : $def['domain'];
        if (! $domain) {
            return false;
        }

        return ($def['unscoped'] ?? false) ? $ctx->canAny($domain, 'write') : $ctx->can($domain, 'write', $row['scope_id'] ?? null);
    }

    /** Registry resources whose parent field points at this type. */
    private function childTypes(string $type): array
    {
        $out = [];
        foreach (Registry::all() as $t => $d) {
            $p = $d['parent'] ?? null;
            if ($p && (Registry::field($d['fields'][$p] ?? 's')['ref'] ?? null) === $type) {
                $out[$t] = $p;
            }
        }
        if ($type === 'documents') {
            $out['document_versions'] = 'document_id';
        }

        return $out;
    }

    private function childCounts(string $snapshot, string $type, string $id, AccessContext $ctx): array
    {
        [$m, $dk] = $this->backups->open($snapshot);
        $out = [];
        foreach ($this->childTypes($type) as $t => $parent) {
            $table = Registry::get($t)['table'] ?? $t;
            $ids = [];
            foreach ($this->backups->rows($m, $dk, $table) as $r) {
                if (($r[$parent] ?? null) === $id && ($r['workspace_id'] ?? null) === $ctx->workspace->id) {
                    $ids[] = $r['id'];
                }
            }
            if ($ids) {
                $out[$t] = ['in_snapshot' => count($ids), 'missing_now' => count($ids) - DB::table($table)->whereIn('id', $ids)->count()];
            }
        }
        sodium_memzero($dk);

        return $out;
    }

    private function restoreChildren(AccessContext $ctx, string $snapshot, string $type, string $id): int
    {
        [$m, $dk] = $this->backups->open($snapshot);
        $n = 0;
        foreach ($this->childTypes($type) as $t => $parent) {
            $def = Registry::get($t) ?? ['domain' => Registry::get($type)['domain'], 'table' => $t];
            $table = $def['table'] ?? $t;
            $cols = array_flip(Schema::getColumnListing($table));
            foreach ($this->backups->rows($m, $dk, $table) as $r) {
                if (($r[$parent] ?? null) !== $id || ($r['workspace_id'] ?? null) !== $ctx->workspace->id || DB::table($table)->where('id', $r['id'])->exists()) {
                    continue;
                }
                if (isset($def['fields']) && ! $this->canWrite($ctx, $def, $r)) {
                    continue;
                }
                DB::table($table)->insert(array_intersect_key($r, $cols));
                $n++;
            }
        }
        sodium_memzero($dk);

        return $n;
    }
}
