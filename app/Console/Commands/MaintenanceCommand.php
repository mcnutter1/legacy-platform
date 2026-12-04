<?php

namespace App\Console\Commands;

use App\Jobs\JobService;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\EquityService;
use App\Services\Filings\FilingService;
use App\Services\Inbound\InboundMail;
use App\Services\Notifications\AlertService;
use App\Services\Notifications\NotificationService;
use App\Services\OutboxProcessor;
use App\Services\Valuation\AssetCurves;
use App\Services\Valuation\AssetValuationService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Cadence;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class MaintenanceCommand extends Command
{
    protected $signature = 'legacy:tick {task : outbox|notify|alerts|prune|integrations|property_taxes|inbound|equity_vesting|asset_values|filings}';

    protected $description = 'Run one bounded maintenance task (outbox dispatch, email delivery, due-date alerts, pruning, scheduled integration syncs)';

    public function handle(OutboxProcessor $outbox, NotificationService $notify, AlertService $alerts): int
    {
        $res = match ($this->argument('task')) {
            'outbox' => $outbox->run(),
            'notify' => $notify->dispatch(),
            'alerts' => $alerts->run(),
            'prune' => $this->prune(),
            'integrations' => $this->integrations(),
            'property_taxes' => $this->propertyTaxes(),
            'inbound' => app(InboundMail::class)->poll(50),
            'equity_vesting' => EquityService::vestDue(),
            'asset_values' => $this->assetValues(),
            'filings' => $this->filings(),
            default => ['error' => 'unknown task'],
        };
        if (array_filter($res, fn ($v) => is_int($v) && $v > 0)) {
            $this->line(json_encode($res));
        }

        return self::SUCCESS;
    }

    /** Roll every business's filing calendar forward (new periods, adopted entries), running as the entity's creator. */
    private function filings(): array
    {
        $stats = ['entities' => 0, 'created' => 0];
        foreach (DB::table('legal_entities')->whereNull('archived_at')->where('auto_filings', true)->where('status', '!=', 'dissolved')->whereNotNull('created_by')->get(['id', 'workspace_id', 'created_by']) as $e) {
            $m = Membership::where('workspace_id', $e->workspace_id)->where('user_id', $e->created_by)->first();
            $u = $m ? User::find($m->user_id) : null;
            if (! $m || ! $u || ! $m->isActive() || $u->disabled_at) {
                continue;
            }
            $ctx = new AccessContext($u, Workspace::findOrFail($e->workspace_id), $m);
            app()->instance(AccessContext::class, $ctx);
            try {
                $stats['created'] += (new FilingService($ctx))->sync($e->id)['created'];
                $stats['entities']++;
            } catch (ApiError) {
                // The creator no longer has write access to this entity; skip it.
            } finally {
                app()->forgetInstance(AccessContext::class);
            }
        }

        return $stats;
    }

    /**
     * Monthly AI value estimates: for each member who added assets that are due, queue one batch job running as them
     * (their grants are re-checked when it runs). No-op while the engine's AI is off.
     */
    private function assetValues(): array
    {
        if (! config('legacy.asset_valuation.ai_enabled')) {
            return ['asset_value_batches' => 0];
        }
        $queued = 0;
        $owners = DB::table('assets')->whereNull('archived_at')->where('status', 'owned')->whereIn('kind', array_keys(AssetCurves::KINDS))
            ->where(fn ($q) => $q->whereNull('auto_valued_at')->orWhere('auto_valued_at', '<', now()->subDays((int) config('legacy.asset_valuation.refresh_days'))))
            ->whereNotNull('created_by')->select('workspace_id', 'created_by')->distinct()->get();
        foreach ($owners as $o) {
            $m = Membership::where('workspace_id', $o->workspace_id)->where('user_id', $o->created_by)->first();
            $u = $m ? User::find($m->user_id) : null;
            if (! $m || ! $u || ! $m->isActive() || $u->disabled_at) {
                continue;
            }
            $ctx = new AccessContext($u, Workspace::findOrFail($o->workspace_id), $m);
            app()->instance(AccessContext::class, $ctx);
            try {
                $queued += AssetValuationService::queue($ctx, null, true) ? 1 : 0;
            } finally {
                app()->forgetInstance(AccessContext::class);
            }
        }

        return ['asset_value_batches' => $queued];
    }

    /** Queue a tax-portal refresh for each linked property that is due, as the member who set it up. */
    private function propertyTaxes(): array
    {
        $queued = 0;
        $skipped = 0;
        $due = DB::table('properties')->whereNotNull('tax_portal_url')->whereNotNull('tax_portal_membership_id')->whereNull('archived_at')->where('status', 'owned')
            ->where('tax_portal_paused', false)->where(fn ($q) => $q->whereNull('tax_portal_next_at')->orWhere('tax_portal_next_at', '<=', now()))->get();
        foreach ($due as $p) {
            $m = Membership::where('workspace_id', $p->workspace_id)->find($p->tax_portal_membership_id);
            $u = $m ? User::find($m->user_id) : null;
            $pending = DB::table('compute_jobs')->where('type', 'property.tax_portal')->where('subject_id', $p->id)->whereIn('status', ['queued', 'leased', 'retryable'])->exists();
            if (! $m || ! $u || ! $m->isActive() || $u->disabled_at || $pending) {
                $skipped++;

                continue;
            }
            $ctx = new AccessContext($u, Workspace::findOrFail($p->workspace_id), $m);
            app()->instance(AccessContext::class, $ctx);
            try {
                app(JobService::class)->enqueue($ctx, 'property.tax_portal', ['property_id' => $p->id, 'scheduled' => true], 'property', $p->id, $p->scope_id, 150);
            } finally {
                app()->forgetInstance(AccessContext::class);
            }
            DB::table('properties')->where('id', $p->id)->update(['tax_portal_next_at' => Cadence::next((int) $p->tax_portal_interval_hours, $p->tax_portal_at, $p->tax_portal_next_at ?? now())]);
            $queued++;
        }

        return ['property_tax_portals_queued' => $queued, 'property_tax_portals_skipped' => $skipped];
    }

    private function integrations(): array
    {
        $queued = 0;
        $skipped = 0;
        $due = DB::table('source_connections')->whereIn('mode', ['mcp', 'api'])->whereIn('status', ['active', 'error'])->whereNotNull('approved_at')->whereNotNull('credential_encrypted')
            ->whereNull('archived_at')->where('schedule_paused', false)->where(fn ($q) => $q->whereNull('next_sync_at')->orWhere('next_sync_at', '<=', now()))->get();
        foreach ($due as $c) {
            $m = Membership::where('workspace_id', $c->workspace_id)->find($c->owner_membership_id);
            $u = $m ? User::find($m->user_id) : null;
            $pending = DB::table('compute_jobs')->where('type', 'integration.sync')->where('subject_id', $c->id)->whereIn('status', ['queued', 'leased', 'retryable'])->exists();
            if (! $m || ! $u || ! $m->isActive() || $u->disabled_at || $pending) {
                $skipped++;

                continue;
            }
            // Runs as the member who approved the connection; their grants are re-checked when the job executes.
            $ctx = new AccessContext($u, Workspace::findOrFail($c->workspace_id), $m);
            app()->instance(AccessContext::class, $ctx);
            try {
                app(JobService::class)->enqueue($ctx, 'integration.sync', ['connection_id' => $c->id, 'dry_run' => false, 'scheduled' => true], 'source_connection', $c->id, $c->scope_id, 150);
            } finally {
                app()->forgetInstance(AccessContext::class);
            }
            DB::table('source_connections')->where('id', $c->id)->update(['next_sync_at' => Cadence::next((int) $c->sync_interval_hours, $c->sync_at, $c->next_sync_at ?? now())]);
            $queued++;
        }

        return ['integrations_queued' => $queued, 'integrations_skipped' => $skipped];
    }

    private function prune(): array
    {
        $out = [
            'idempotency' => DB::table('idempotency_keys')->where('expires_at', '<', now())->delete(),
            'nonces' => DB::table('auth_callback_nonces')->where('expires_at', '<', now())->delete(),
            'download_tokens' => DB::table('download_tokens')->where('expires_at', '<', now()->subDay())->delete(),
            'oauth_codes' => DB::table('oauth_codes')->where('expires_at', '<', now()->subDay())->delete(),
            'upload_links' => DB::table('upload_links')->where('expires_at', '<', now()->subDays(7))->delete(),
            'jobs' => DB::table('compute_jobs')->whereIn('status', ['succeeded', 'cancelled'])->where('finished_at', '<', now()->subDays(30))->delete(),
            'sessions' => DB::table('sessions')->where('last_activity', '<', time() - 86400 * 2)->delete(),
        ];
        $dir = (string) config('legacy.vault.job_dir');
        $stale = 0;
        if (is_dir($dir)) {
            foreach (File::directories($dir) as $d) {
                if (filemtime($d) < time() - 3600) {
                    File::deleteDirectory($d);
                    $stale++;
                }
            }
        }
        $out['stale_job_dirs'] = $stale;

        return $out;
    }
}
