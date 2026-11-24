<?php

namespace App\Http\Controllers\Api;

use App\Jobs\JobService;
use App\Models\ComputeJob;
use App\Resources\ResourceService;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Cadence;
use App\Support\Heartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Every automated puller in one place: scheduled data-source syncs, on-demand public-record pulls, system tasks and run history. */
class ScheduleController extends ApiController
{
    /** job type => [subject table, domain] used to decide who may see a run. */
    private const JOB_SUBJECTS = ['integration.sync' => ['source_connections', 'ledger'], 'property.county_records' => ['properties', 'real_estate'], 'property.tax_portal' => ['properties', 'real_estate']];

    private const PROPERTY_JOBS = ['property.county_records', 'property.tax_portal'];

    public function index(): JsonResponse
    {
        $ctx = $this->ctx();
        $conns = $ctx->constrain(DB::table('source_connections'), 'ledger')->whereNull('archived_at')->whereIn('mode', ['mcp', 'api'])->orderBy('provider')->orderBy('label')->get();
        $props = $ctx->constrain(DB::table('properties'), 'real_estate')->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'scope_id', 'county', 'mun_code', 'block', 'lot', 'status',
            'tax_portal_url', 'tax_portal_membership_id', 'tax_portal_synced_at', 'tax_portal_status', 'tax_portal_error', 'tax_portal_interval_hours', 'tax_portal_at', 'tax_portal_paused', 'tax_portal_next_at', 'edit_version']);
        $jobs = $this->visibleJobs($conns->pluck('id'), $props->pluck('id'), 300);
        $byConn = $jobs->where('type', 'integration.sync')->groupBy('subject_id');
        $byProp = $jobs->where('type', 'property.county_records')->groupBy('subject_id');
        $byPortal = $jobs->where('type', 'property.tax_portal')->groupBy('subject_id');
        $beats = DB::table('scheduler_heartbeats')->get()->keyBy('task');

        return $this->ok([
            'now' => now()->toIso8601String(),
            'timezone' => Cadence::TZ,
            'sources' => $conns->map(function ($c) use ($ctx, $byConn) {
                $runs = $byConn[$c->id] ?? collect();
                $scheduled = $c->approved_at && $c->credential_encrypted && in_array($c->status, ['active', 'error'], true) && ! $c->schedule_paused;

                return ['id' => $c->id, 'provider' => $c->provider, 'label' => $c->label, 'status' => $c->status, 'approved' => (bool) $c->approved_at,
                    'authorized' => (bool) $c->credential_encrypted, 'interval_hours' => (int) $c->sync_interval_hours, 'at' => $c->sync_at, 'paused' => (bool) $c->schedule_paused, 'scheduled' => $scheduled,
                    'next_run_at' => $scheduled ? $this->iso($c->next_sync_at ?? now()) : null, 'last_success_at' => $this->iso($c->last_success_at),
                    'last_attempt_at' => $this->iso($c->last_sync_at), 'last_error' => $c->last_error, 'edit_version' => (int) $c->edit_version,
                    'can_edit' => $ctx->can('ledger', 'write', $c->scope_id),
                    'can_run' => $ctx->can('ledger', 'write', $c->scope_id) && (bool) $c->approved_at && (bool) $c->credential_encrypted,
                    'blocked_reason' => match (true) {
                        ! $c->credential_encrypted => 'Not authorized',
                        $c->status === 'needs_auth' => 'Authorization expired; reconnect',
                        ! $c->approved_at => 'Preview and approve on the Integrations page',
                        default => null,
                    },
                    'runs' => $runs->take(10)->map(fn ($j) => $this->summary($j))->values()];
            })->values(),
            'tax_portals' => $props->filter(fn ($p) => $p->tax_portal_url)->map(function ($p) use ($ctx, $byPortal) {
                $scheduled = $p->status === 'owned' && $p->tax_portal_membership_id && ! $p->tax_portal_paused;

                return ['id' => $p->id, 'label' => $p->name, 'interval_hours' => (int) $p->tax_portal_interval_hours, 'at' => $p->tax_portal_at, 'paused' => (bool) $p->tax_portal_paused,
                    'scheduled' => (bool) $scheduled, 'next_run_at' => $scheduled ? $this->iso($p->tax_portal_next_at ?? now()) : null,
                    'last_success_at' => $p->tax_portal_status === 'ok' ? $this->iso($p->tax_portal_synced_at) : null, 'status' => $p->tax_portal_status, 'last_error' => $p->tax_portal_error,
                    'edit_version' => (int) $p->edit_version, 'can_edit' => $ctx->can('real_estate', 'write', $p->scope_id), 'can_run' => $ctx->can('real_estate', 'write', $p->scope_id),
                    'blocked_reason' => match (true) {
                        $p->status !== 'owned' => 'Property is not marked owned',
                        ! $p->tax_portal_membership_id => 'Run once to authorize scheduled refreshes',
                        default => null,
                    },
                    'runs' => ($byPortal[$p->id] ?? collect())->take(10)->map(fn ($j) => $this->summary($j))->values()];
            })->values(),
            'on_demand' => $props->map(fn ($p) => [
                'kind' => 'county_records', 'label' => 'County tax card & clerk records', 'subject_id' => $p->id, 'subject' => $p->name, 'county' => $p->county,
                'can_run' => $ctx->can('real_estate', 'write', $p->scope_id) && \App\Services\RealEstate\CountyRecordsService::supports($p),
                'blocked_reason' => ! in_array(strtoupper((string) $p->county), \App\Services\RealEstate\CountyRecordsService::COUNTIES, true) ? 'Only Monmouth and Ocean counties are integrated' : (! $p->block || ! $p->lot || ! $p->mun_code ? 'Look up public records first (block and lot)' : null),
                'runs' => ($byProp[$p->id] ?? collect())->take(10)->map(fn ($j) => $this->summary($j))->values(),
            ])->values(),
            'system' => collect(Heartbeat::TASKS)->map(fn ($t, $k) => ['task' => $k, 'label' => $t[0], 'cadence' => $t[1], 'description' => $t[2],
                'last_started_at' => $this->iso($beats[$k]->last_started_at ?? null), 'last_finished_at' => $this->iso($beats[$k]->last_finished_at ?? null),
                'last_status' => $beats[$k]->last_status ?? null, 'last_duration_ms' => $beats[$k]->last_duration_ms ?? null, 'failures' => (int) ($beats[$k]->failures ?? 0)])->values(),
            'queue' => [
                'queued' => ComputeJob::where('workspace_id', $ctx->workspace->id)->whereIn('status', ['queued', 'retryable'])->count(),
                'running' => ComputeJob::where('workspace_id', $ctx->workspace->id)->where('status', 'leased')->count(),
            ],
            'history' => $jobs->take(50)->map(fn ($j) => $this->summary($j) + ['subject' => $j->type === 'integration.sync'
                ? ($conns->firstWhere('id', $j->subject_id)->label ?? null) : ($props->firstWhere('id', $j->subject_id)->name ?? null)])->values(),
        ]);
    }

    /** Edit a property tax-portal schedule: every N hours, at HH:MM Eastern, or paused. */
    public function updateTaxPortal(Request $r, string $property): JsonResponse
    {
        $p = (new ResourceService($this->ctx()))->find('properties', $property, 'write');
        if (! $p->tax_portal_url) {
            throw ApiError::unsupported('Add the tax portal link to this property first.');
        }
        if ($this->ifMatch($r) !== (int) $p->edit_version) {
            throw ApiError::conflict('This property changed. Reload and try again.');
        }
        $d = $this->validated($r, ['interval_hours' => 'nullable|integer|min:1|max:720', 'at' => ['nullable', 'string', 'regex:'.Cadence::AT], 'paused' => 'nullable|boolean']);
        $hours = (int) ($d['interval_hours'] ?? $p->tax_portal_interval_hours);
        $at = array_key_exists('at', $d) ? ($d['at'] ?: null) : $p->tax_portal_at;
        $set = ['tax_portal_interval_hours' => $hours, 'tax_portal_at' => $at, 'tax_portal_paused' => (bool) ($d['paused'] ?? $p->tax_portal_paused),
            'tax_portal_next_at' => Cadence::next($hours, $at, $p->tax_portal_synced_at), 'edit_version' => (int) $p->edit_version + 1, 'updated_at' => now()];
        // Whoever sets the schedule is the member it runs as; their grants are re-checked on every run.
        $set['tax_portal_membership_id'] = $this->ctx()->membership->id;
        DB::table('properties')->where('id', $p->id)->update($set);
        Audit::log('property.tax_portal_schedule', 'property', $p->id, array_intersect_key($set, array_flip(['tax_portal_interval_hours', 'tax_portal_at', 'tax_portal_paused'])), scopeId: $p->scope_id);

        return $this->ok(['id' => $p->id, 'edit_version' => $set['edit_version'], 'next_run_at' => $set['tax_portal_next_at']->toIso8601String()]);
    }

    /** Queue a tax-portal refresh now; the run shows in history like a scheduled one. */
    public function runTaxPortal(string $property): JsonResponse
    {
        $ctx = $this->ctx();
        $p = (new ResourceService($ctx))->find('properties', $property, 'write');
        if (! $p->tax_portal_url) {
            throw ApiError::unsupported('Add the tax portal link to this property first.');
        }
        $pending = ComputeJob::where('workspace_id', $ctx->workspace->id)->where('type', 'property.tax_portal')->where('subject_id', $p->id)->whereIn('status', ['queued', 'leased', 'retryable'])->first();
        if ($pending) {
            return $this->ok(['job' => $pending->present()]);
        }
        DB::table('properties')->where('id', $p->id)->update(['tax_portal_membership_id' => $ctx->membership->id]);
        $job = app(JobService::class)->enqueue($ctx, 'property.tax_portal', ['property_id' => $p->id], 'property', $p->id, $p->scope_id);

        return $this->ok(['job' => $job->present()], 202);
    }

    /** Full status output of one run: parameters, timing, attempts, result or error, metrics. */
    public function job(string $job): JsonResponse
    {
        $j = Str::isUlid($job) ? ComputeJob::where('workspace_id', $this->ctx()->workspace->id)->find($job) : null;
        if (! $j || ! $this->canSee($j)) {
            throw ApiError::notFound();
        }

        return $this->ok($this->summary($j) + [
            'params' => array_filter((array) $j->params, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY),
            'result' => $j->result, 'error' => $j->error, 'metrics' => $j->metrics, 'max_attempts' => $j->max_attempts,
            'available_at' => $this->iso($j->available_at), 'cancel_requested_at' => $this->iso($j->cancel_requested_at),
            'initiated_by_you' => $j->initiator_membership_id === $this->ctx()->membership->id,
        ]);
    }

    private function visibleJobs(Collection $connIds, Collection $propIds, int $limit): Collection
    {
        $ctx = $this->ctx();

        return ComputeJob::where('workspace_id', $ctx->workspace->id)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('type', 'integration.sync')->whereIn('subject_id', $connIds))
                ->orWhere(fn ($w) => $w->whereIn('type', self::PROPERTY_JOBS)->whereIn('subject_id', $propIds)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
    }

    private function canSee(ComputeJob $j): bool
    {
        if ($j->initiator_membership_id === $this->ctx()->membership->id) {
            return true;
        }
        [$table, $domain] = self::JOB_SUBJECTS[$j->type] ?? [null, null];

        return $table && $j->subject_id && $this->ctx()->constrain(DB::table($table), $domain)->where('id', $j->subject_id)->exists();
    }

    private function summary(ComputeJob $j): array
    {
        $done = $j->finished_at ?? null;

        return ['id' => $j->id, 'type' => $j->type, 'subject_id' => $j->subject_id, 'status' => $j->status, 'attempts' => (int) $j->attempts,
            'trigger' => ! empty($j->params['scheduled']) ? 'scheduled' : 'manual', 'dry_run' => ! empty($j->params['dry_run']),
            'created_at' => $this->iso($j->created_at), 'started_at' => $this->iso($j->started_at), 'finished_at' => $this->iso($done),
            'duration_s' => $j->started_at && $done ? round($done->getTimestamp() - $j->started_at->getTimestamp(), 1) : null,
            'changes' => $j->status === 'succeeded' ? self::changes((array) $j->result) : null,
            'error' => $j->error ? mb_substr((string) $j->error, 0, 300) : null];
    }

    /** Counts and amounts a run reported (non-zero numbers and list sizes), for the "what changed" column. */
    private static function changes(array $result): array
    {
        $out = [];
        foreach ($result as $k => $v) {
            if (! is_string($k) || str_starts_with($k, '_') || str_ends_with($k, '_id')) {
                continue;
            }
            if (is_array($v) && array_is_list($v)) {
                $v = count($v);
            }
            if ((is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) && (float) $v != 0.0) {
                $out[$k] = $v;
            }
        }

        return array_slice($out, 0, 16, true);
    }

    private function iso(mixed $v): ?string
    {
        return $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
    }
}
