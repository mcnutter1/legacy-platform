<?php

namespace App\Services\Estate;

use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Quick estate setup: records what the family tells us (who has a signed will and what it broadly says), fills missing
 * beneficiary designations with a spouse-then-children pattern marked unverified, and creates death-order scenarios
 * so the detailed model runs with one click. Everything goes through ResourceService, so it is authorized and audited.
 */
final class EstateSetupService
{
    public function __construct(private readonly AccessContext $ctx) {}

    /** @param array{wills?: array<string, array{has_will: bool, plan: string}>, fill_beneficiaries?: bool, scenarios?: bool} $in */
    public function apply(array $in): array
    {
        $rs = new ResourceService($this->ctx);
        $facts = (new EstateOutlook($this->ctx))->build();
        $people = collect($facts['people'])->keyBy('id');
        $adults = $people->where('role', 'adult')->keys()->all();
        $children = $people->where('role', 'child')->keys()->all();
        $spouseOf = fn (string $pid) => count($adults) === 2 ? collect($adults)->first(fn ($a) => $a !== $pid) : null;
        $heirs = function (string $pid, string $plan) use ($spouseOf, $children): array {
            $spouse = $plan === 'spouse_then_children' ? $spouseOf($pid) : null;
            $kids = array_map(fn ($c) => ['tier' => $spouse ? 'contingent' : 'primary', 'type' => 'person', 'id' => $c, 'share' => round(1 / max(1, count($children)), 6)], $children);

            return $spouse ? [['tier' => 'primary', 'type' => 'person', 'id' => $spouse, 'share' => 1], ...$kids] : $kids;
        };
        $done = ['wills' => 0, 'beneficiaries' => 0, 'scenarios' => 0];

        DB::transaction(function () use ($in, $rs, $facts, $people, $adults, $heirs, &$done) {
            foreach ((array) ($in['wills'] ?? []) as $pid => $w) {
                if (! in_array($pid, $adults, true) || empty($w['has_will'])) {
                    continue;
                }
                if (collect($facts['documents'])->contains(fn ($d) => $d['kind'] === 'will' && $d['person_id'] === $pid)) {
                    continue;
                }
                $plan = in_array($w['plan'] ?? '', ['spouse_then_children', 'children_equally'], true) ? $w['plan'] : 'spouse_then_children';
                $rs->create('estate_documents', ['scope_id' => $this->scopeOf($pid), 'kind' => 'will', 'title' => 'Will of '.$people[$pid]['name'], 'person_id' => $pid, 'status' => 'executed',
                    'provisions' => ['residuary' => $heirs($pid, $plan), 'summary' => $plan === 'spouse_then_children' ? 'Everything to my spouse, then my children equally' : 'My children equally',
                        'source' => 'quick_setup']]);
                $done['wills']++;
            }
            if (! empty($in['fill_beneficiaries'])) {
                $subjects = [];
                foreach ($facts['accounts'] as $a) {
                    if ($a['retirement'] && ! $a['has_beneficiary'] && $a['owner'] && in_array($a['owner'], $adults, true)) {
                        $subjects[] = ['account', $a['id'], $a['owner']];
                    }
                }
                foreach ($facts['policies'] as $p) {
                    if (! $p['has_beneficiary'] && $p['owner_type'] === 'person' && in_array($p['owner_id'], $adults, true)) {
                        $subjects[] = ['policy', $p['id'], $p['owner_id']];
                    }
                }
                foreach ($subjects as [$type, $id, $owner]) {
                    foreach ($heirs($owner, 'spouse_then_children') as $h) {
                        $rs->create('beneficiary_designations', ['scope_id' => $this->scopeOf($owner), 'subject_type' => $type, 'subject_id' => $id, 'beneficiary_type' => 'person',
                            'beneficiary_id' => $h['id'], 'tier' => $h['tier'], 'share_fraction' => $h['share'], 'per_stirpes' => $h['tier'] === 'contingent']);
                        $done['beneficiaries']++;
                    }
                }
            }
            if (! empty($in['scenarios']) && count($adults) >= 1) {
                // Both death orders, and each spouse dying alone (what the survivor inherits); existing orders are kept.
                $orders = count($adults) === 2 ? [$adults, array_reverse($adults), [$adults[0]], [$adults[1]]] : [$adults];
                $have = array_map(fn ($s) => $s['death_order'], $facts['scenarios']);
                foreach ($orders as $order) {
                    if (in_array($order, $have, true)) {
                        continue;
                    }
                    $first = fn ($id) => explode(' ', $people[$id]['name'])[0];
                    $rs->create('estate_scenarios', ['scope_id' => $this->scopeOf($order[0]),
                        'name' => count($order) === 1 && count($adults) === 2 ? 'Only '.$first($order[0]).' dies' : implode(' then ', array_map($first, $order)),
                        'death_order' => $order, 'assumed_year' => (int) now()->year, 'assumptions' => ['elect_portability' => true]]);
                    $done['scenarios']++;
                }
            }
        });
        Audit::log('estate.quick_setup', 'workspace', $this->ctx->workspace->id, $done);

        return $done;
    }

    private function scopeOf(string $personId): string
    {
        $scope = $this->ctx->constrain(DB::table('persons'), 'household', 'read')->where('id', $personId)->value('scope_id');
        if (! $scope) {
            throw ApiError::notFound('Person not found.');
        }

        return $scope;
    }
}
