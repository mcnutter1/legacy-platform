<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupService;
use Illuminate\Console\Command;

class BackupCommand extends Command
{
    protected $signature = 'legacy:backup
        {action=run : run | verify | drill | list | vault-sync}
        {--snapshot= : Snapshot id for verify/drill (default: newest)}
        {--kind= : hourly | daily | monthly (run; default by the clock)}
        {--from-store : list: read snapshots from the bucket instead of this database}';

    protected $description = 'Offsite encrypted snapshots: take one, verify one, run a restore drill, or list them';

    public function handle(): int
    {
        if (! BackupService::configured()) {
            $this->warn('Backups are not configured (set BACKUP_S3_BUCKET).');

            return self::SUCCESS;
        }
        $b = new BackupService;
        $action = (string) $this->argument('action');
        $res = match ($action) {
            'run' => $b->run($this->option('kind') ?: null),
            'verify' => $b->verify($this->option('snapshot') ?: null),
            'drill' => $b->drill($this->option('snapshot') ?: null),
            'vault-sync' => $b->syncVault(),
            'list' => ['snapshots' => $b->snapshots((bool) $this->option('from-store'), 50)],
            default => null,
        };
        if ($res === null) {
            $this->error("Unknown action {$action}");

            return self::INVALID;
        }
        if ($action === 'list') {
            $this->table(['snapshot', 'kind', 'status', 'rows', 'verified', 'drill'], array_map(fn ($s) => [$s['snapshot_id'], $s['kind'], $s['status'] ?? '', $s['rows'] ?? '',
                $s['verify_status'] ?? '', $s['drill_status'] ?? ''], $res['snapshots']));

            return self::SUCCESS;
        }
        $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return ($res['status'] ?? 'ok') === 'ok' ? self::SUCCESS : self::FAILURE;
    }
}
