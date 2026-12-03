<?php

namespace App\Http\Controllers\Api;

use App\Services\Backup\BackupBrowser;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Support\KeyRing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BackupController extends ApiController
{
    /** Settings › Backups: key custody, recent snapshots with their verification and drill results. */
    public function index(): JsonResponse
    {
        $runs = BackupService::configured() ? DB::table('backup_runs')->orderByDesc('started_at')->limit(300)->get() : collect();
        $present = fn ($r) => $r ? ['snapshot_id' => $r->snapshot_id, 'kind' => $r->kind, 'status' => $r->status, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at,
            'tables' => (int) $r->tables, 'rows' => (int) $r->rows, 'bytes' => (int) $r->bytes, 'vault_total' => (int) $r->vault_total, 'vault_new' => (int) $r->vault_new, 'vault_bytes' => $r->vault_bytes !== null ? (int) $r->vault_bytes : null,
            'error' => $r->status === 'failed' ? 'Backup failed; see the server log.' : null,
            'verify_status' => $r->verify_status, 'verified_at' => $r->verified_at, 'drill_status' => $r->drill_status, 'drilled_at' => $r->drilled_at] : null;

        return $this->ok([
            'configured' => BackupService::configured(),
            'store' => BackupService::configured() ? (config('legacy.backup.driver') === 'local' ? 'local' : 's3://'.config('legacy.backup.bucket')) : null,
            'keys' => KeyRing::mode(),
            'latest' => $present($runs->firstWhere('status', 'ok')),
            'last_verified' => $present($runs->whereNotNull('verified_at')->sortByDesc('verified_at')->first()),
            'last_drill' => $present($runs->whereNotNull('drilled_at')->sortByDesc('drilled_at')->first()),
            'runs' => $runs->map($present)->values(),
            'schedule' => ['backup' => 'Hourly at :05 (02:05 UTC is kept as the daily; the 1st as the monthly)', 'verify' => 'Daily at 04:30', 'drill' => 'Sundays at 05:10'],
        ]);
    }

    /** Folder view of a snapshot: areas and record types this member can read, counted as unchanged, changed or deleted since. */
    public function tree(string $snapshot): JsonResponse
    {
        return $this->ok((new BackupBrowser($this->ctx()))->tree($this->snapshot($snapshot)));
    }

    public function records(Request $r, string $snapshot): JsonResponse
    {
        $d = $this->validated($r, ['type' => 'required|string|max:64', 'status' => 'nullable|in:all,same,changed,deleted,archived', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1']);

        return $this->ok((new BackupBrowser($this->ctx()))->records($this->snapshot($snapshot), $d['type'], $d['status'] ?? null, $d['q'] ?? null, (int) ($d['page'] ?? 1)));
    }

    /** Restore several records of one type: deleted ones come back; with overwrite, changed ones roll back to the snapshot. */
    public function restoreMany(Request $r): JsonResponse
    {
        $d = $this->validated($r, ['snapshot_id' => 'required|string|max:40', 'type' => 'required|string|max:64', 'ids' => 'required|array|min:1|max:500', 'ids.*' => 'string|max:26',
            'overwrite' => 'nullable|boolean']);
        $this->privileged();

        return $this->ok((new BackupBrowser($this->ctx()))->restoreMany($this->snapshot($d['snapshot_id']), $d['type'], $d['ids'], (bool) ($d['overwrite'] ?? false)));
    }

    private function snapshot(string $id): string
    {
        if (! preg_match('/^[0-9]{8}T[0-9]{6,9}Z$/', $id) || ! DB::table('backup_runs')->where('snapshot_id', $id)->where('status', 'ok')->exists()) {
            throw \App\Support\ApiError::notFound();
        }

        return $id;
    }

    public function preview(Request $r): JsonResponse
    {
        $d = $this->validated($r, ['snapshot_id' => 'required|string|max:40', 'type' => 'required|string|max:64', 'id' => 'required|string|max:26', 'include_children' => 'nullable|boolean']);

        return $this->ok((new RestoreService(new BackupService))->preview($this->ctx(), $d['snapshot_id'], $d['type'], $d['id'], (bool) ($d['include_children'] ?? false)));
    }

    /** Put one record (and optionally its deleted child records) back as it was in a snapshot. */
    public function restore(Request $r): JsonResponse
    {
        $d = $this->validated($r, ['snapshot_id' => 'required|string|max:40', 'type' => 'required|string|max:64', 'id' => 'required|string|max:26', 'include_children' => 'nullable|boolean']);
        $this->privileged();

        return $this->ok((new RestoreService(new BackupService))->restore($this->ctx(), $d['snapshot_id'], $d['type'], $d['id'], (bool) ($d['include_children'] ?? false)));
    }
}
