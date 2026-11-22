<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\Scope;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InsuranceScheduleImporter;
use App\Support\AccessContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Load a normalized insurance schedule (JSON) as a member of the workspace; that member's grants apply. */
class InsuranceImportCommand extends Command
{
    protected $signature = 'legacy:insurance-import {file : JSON with assets[] and policies[]} {--workspace=} {--user= : email of the acting member} {--scope= : scope id (default: joint)} {--dry-run}';

    protected $description = 'Import insurance policies, coverage lines and premium history, linking properties, assets and people';

    public function handle(): int
    {
        $doc = json_decode((string) @file_get_contents($this->argument('file')), true);
        if (! is_array($doc)) {
            $this->error('File is not readable JSON.');

            return self::FAILURE;
        }
        $ws = Workspace::findOrFail($this->option('workspace'));
        $user = User::where('email', $this->option('user'))->firstOrFail();
        $m = Membership::where('workspace_id', $ws->id)->where('user_id', $user->id)->where('status', 'active')->firstOrFail();
        $ctx = new AccessContext($user, $ws, $m);
        app()->instance(AccessContext::class, $ctx);
        $scope = $this->option('scope') ?: Scope::where('workspace_id', $ws->id)->where('kind', 'joint')->value('id');

        DB::beginTransaction();
        try {
            $report = (new InsuranceScheduleImporter($ctx, $scope))->import($doc);
            $this->option('dry-run') ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT));
        $this->info($this->option('dry-run') ? 'Dry run: nothing saved.' : 'Imported.');

        return self::SUCCESS;
    }
}
