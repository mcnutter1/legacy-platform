<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use Illuminate\Console\Command;

/**
 * Bulk restores from an offsite snapshot. Element (single record) restores are in the app under Settings › Backups.
 *   Recover deleted rows:        legacy:restore 20261129T210500Z
 *   One workspace, roll back:    legacy:restore 20261129T210500Z --workspace=01… --mode=overwrite
 *   A few tables:                legacy:restore 20261129T210500Z --table=accounts --table=balance_snapshots
 *   Disaster recovery (empty DB after `migrate`): legacy:restore 20261129T210500Z --vault
 */
class RestoreCommand extends Command
{
    protected $signature = 'legacy:restore
        {snapshot : Snapshot id (see legacy:backup list --from-store)}
        {--table=* : Only these tables}
        {--workspace= : Only rows of this workspace}
        {--mode=missing : missing (insert rows that are gone) | overwrite (also replace existing rows with the snapshot version)}
        {--vault : Also copy back vault files that are missing locally}
        {--dry-run : Report what would change}
        {--force : Skip the confirmation}';

    protected $description = 'Restore tables, a workspace or everything from an offsite snapshot';

    public function handle(): int
    {
        $mode = (string) $this->option('mode');
        $tables = $this->option('table') ?: null;
        $scope = ($tables ? implode(', ', $tables) : 'all tables').($this->option('workspace') ? ' of workspace '.$this->option('workspace') : '');
        if (! $this->option('dry-run') && ! $this->option('force')
            && ! $this->confirm("Restore {$scope} from {$this->argument('snapshot')} in mode '{$mode}'? A fresh snapshot is taken first.")) {
            return self::FAILURE;
        }
        $b = new BackupService;
        if (! $this->option('dry-run') && \Illuminate\Support\Facades\Schema::hasTable('backup_runs') && \Illuminate\Support\Facades\Schema::hasTable('workspaces')
            && \Illuminate\Support\Facades\DB::table('workspaces')->exists()) {
            $pre = $b->run('daily');
            $this->info("Pre-restore snapshot {$pre['snapshot_id']} taken.");
        }
        $res = (new RestoreService($b))->restoreTables((string) $this->argument('snapshot'), $tables, null, $mode, $this->option('workspace') ?: null, (bool) $this->option('dry-run'));
        if ($this->option('vault') && ! $this->option('dry-run')) {
            $res['vault_files'] = (new RestoreService($b))->restoreVault();
        }
        foreach ($this->option('workspace') ? [$this->option('workspace')] : \Illuminate\Support\Facades\DB::table('workspaces')->pluck('id')->all() as $ws) {
            \App\Support\Audit::log('backup.bulk_restored', 'backup', (string) $this->argument('snapshot'), ['mode' => $mode, 'tables' => $tables,
                'dry_run' => (bool) $this->option('dry-run'), 'inserted' => $res['inserted'], 'updated' => $res['updated']], $ws);
        }
        $this->line(json_encode($res, JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
