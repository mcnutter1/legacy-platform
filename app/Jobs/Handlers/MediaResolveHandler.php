<?php

namespace App\Jobs\Handlers;

use App\Jobs\JobHandler;
use App\Models\ComputeJob;
use App\Resources\Registry;
use App\Services\Media\MediaService;
use App\Support\AccessContext;
use Illuminate\Support\Facades\DB;

/**
 * PHP-only: find logos and photos for records (one record, or a batch of those still missing one). All outbound
 * fetching happens here, never in a web request; every record is read through the initiator's access.
 */
class MediaResolveHandler implements JobHandler
{
    public function authorization(ComputeJob $job): array
    {
        return [];
    }

    public function runnerType(): ?string
    {
        return null;
    }

    public function prepare(ComputeJob $job, AccessContext $ctx): array
    {
        $svc = new MediaService($ctx);
        $type = $job->params['subject_type'] ?? null;
        $id = $job->params['subject_id'] ?? null;
        $todo = [];
        if ($type && $id && isset(MediaService::SUBJECTS[$type])) {
            [, $domain] = MediaService::SUBJECTS[$type];
            $def = Registry::get($type);
            $q = DB::table($def['table'] ?? $type)->where('id', $id)->whereNull('archived_at');
            ($def['unscoped'] ?? false) ? $q->where('workspace_id', $ctx->workspace->id) : $ctx->constrain($q, $domain, 'write');
            if ($row = $q->first()) {
                if (! empty($job->params['force'])) {
                    DB::table('record_media')->where('workspace_id', $ctx->workspace->id)->where('subject_type', $type)->where('subject_id', $row->id)->where('status', 'auto')->update(['fingerprint' => null]);
                }
                $todo[] = [$type, $row];
            }
        } else {
            $todo = $svc->pending($type && isset(MediaService::SUBJECTS[$type]) ? $type : null);
        }
        $found = 0;
        $bySource = [];
        foreach ($todo as [$t, $row]) {
            $r = $svc->resolve($t, $row);
            if ($r['found']) {
                $found++;
                $bySource[$r['source']] = ($bySource[$r['source']] ?? 0) + 1;
            }
        }
        $more = ! $id && count($todo) >= (int) config('legacy.media.batch');
        if ($more) {
            MediaService::queue($ctx);
        }

        return ['_done' => ['searched' => count($todo), 'found' => $found, 'by_source' => $bySource, 'more' => $more]];
    }

    public function commit(ComputeJob $job, AccessContext $ctx, array $result): array
    {
        return $result;
    }
}
