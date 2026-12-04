<?php

namespace App\Services\Valuation;

use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * What an item would cost to replace for insurance, kept apart from market value: the latest accepted valuation with
 * purpose "insurance" (an insurer-facing appraisal) or "replacement" (a replacement-cost estimate). Only a valuation
 * made by appraisal counts as an appraisal for scheduling; anything else is an estimate. Callers pass rows they have
 * already authorized.
 */
final class InsuredValue
{
    /** @return array{value: string, purpose: string, method: string, as_of: string, appraisal: bool, low: ?string, high: ?string, source: ?string}|null */
    public static function for(string $workspaceId, string $type, string $id): ?array
    {
        $v = DB::table('valuations')->where('workspace_id', $workspaceId)->where('subject_type', $type)->where('subject_id', $id)
            ->whereIn('purpose', ['insurance', 'replacement'])->where('status', 'accepted')->whereNull('archived_at')->where('as_of', '<=', now()->toDateString())
            ->orderByDesc('as_of')->orderByRaw("CASE purpose WHEN 'insurance' THEN 0 ELSE 1 END")->orderByDesc('created_at')->first();
        if (! $v) {
            return null;
        }
        $appraised = DB::table('valuations')->where('workspace_id', $workspaceId)->where('subject_type', $type)->where('subject_id', $id)
            ->whereIn('purpose', ['insurance', 'replacement'])->where('status', 'accepted')->whereNull('archived_at')->where('method', 'appraisal')->max('as_of');

        return ['value' => Dec::norm($v->value), 'purpose' => $v->purpose, 'method' => $v->method, 'as_of' => substr((string) $v->as_of, 0, 10), 'appraisal' => $v->method === 'appraisal',
            'appraised_on' => $appraised ? substr((string) $appraised, 0, 10) : null, 'low' => $v->low !== null ? Dec::norm($v->low) : null, 'high' => $v->high !== null ? Dec::norm($v->high) : null,
            'source' => $v->source];
    }

    /** Coverage lines that name this item, with the limit each carries. */
    public static function scheduled(string $workspaceId, string $type, string $id): array
    {
        $subject = $type === 'asset' ? 'asset' : 'property';

        return DB::table('policy_coverages as c')->join('insurance_policies as p', 'p.id', '=', 'c.policy_id')->where('c.workspace_id', $workspaceId)
            ->where('c.subject_type', $subject)->where('c.subject_id', $id)->whereNull('c.archived_at')->whereNull('p.archived_at')->where('p.status', 'active')
            ->where(fn ($q) => $q->whereNull('c.line_kind')->orWhere('c.line_kind', 'coverage'))
            ->get(['p.id as policy_id', 'p.name as policy', 'p.kind', 'c.coverage', 'c.limit_amount'])
            ->map(fn ($r) => ['policy_id' => $r->policy_id, 'policy' => $r->policy, 'kind' => $r->kind, 'coverage' => $r->coverage, 'limit' => $r->limit_amount !== null ? Dec::norm($r->limit_amount) : null])->all();
    }
}
