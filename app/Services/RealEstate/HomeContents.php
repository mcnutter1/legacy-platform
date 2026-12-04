<?php

namespace App\Services\RealEstate;

use App\Resources\Taxonomy;
use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Belongings kept at each home: owned personal-property assets whose "Stored at" is the property. Their replacement
 * value counts toward the home's personal property (Coverage C) estimate. Vehicles, boats, trailers and aircraft record
 * where they are kept but are insured on their own policies, so they never count. Only assets the caller can see.
 */
final class HomeContents
{
    /** Valuation purposes in order of preference for what an item would cost to replace. */
    private const PURPOSES = ['replacement', 'insurance', 'market'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** @return array<string, array{total: string, count: int, unvalued: int, scheduled: int, items: list<array<string, mixed>>}> property id → contents */
    public function byProperty(array $propertyIds): array
    {
        if (! $propertyIds || ! $this->ctx->canAny('assets')) {
            return [];
        }
        $assets = $this->ctx->constrain(DB::table('assets'), 'assets', 'read')->whereNull('archived_at')->where('status', 'owned')
            ->whereIn('stored_at_property_id', $propertyIds)->whereIn('kind', Taxonomy::PERSONAL_PROPERTY_ASSETS)->orderBy('name')->get();
        if ($assets->isEmpty()) {
            return [];
        }
        $values = $this->values($assets);
        $scheduled = DB::table('policy_coverages')->where('workspace_id', $this->ctx->workspace->id)->whereNull('archived_at')->where('subject_type', 'asset')
            ->whereIn('subject_id', $assets->pluck('id'))->pluck('subject_id')->flip();
        $out = [];
        foreach ($assets as $a) {
            [$value, $basis] = $values[$a->id] ?? [null, null];
            $row = &$out[$a->stored_at_property_id];
            $row ??= ['total' => '0', 'count' => 0, 'unvalued' => 0, 'scheduled' => 0, 'items' => []];
            $row['count']++;
            $row['unvalued'] += $value === null ? 1 : 0;
            $row['scheduled'] += isset($scheduled[$a->id]) ? 1 : 0;
            $row['total'] = $value === null ? $row['total'] : Dec::add($row['total'], $value);
            $row['items'][] = ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'value' => $value, 'basis' => $basis, 'scheduled' => isset($scheduled[$a->id])];
            unset($row);
        }
        foreach ($out as &$row) {
            $row['total'] = Dec::round($row['total'], 2);
            foreach ($row['items'] as &$item) {
                $item['value'] = $item['value'] === null ? null : Dec::round($item['value'], 2);
            }
            unset($item);
        }

        return $out;
    }

    /** Best replacement estimate per asset: a replacement/insurance appraisal, then market value, then cost. */
    private function values(Collection $assets): array
    {
        $vals = DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', 'asset')->whereIn('subject_id', $assets->pluck('id'))
            ->whereIn('purpose', self::PURPOSES)->where('status', 'accepted')->whereNull('archived_at')->where('as_of', '<=', now()->toDateString())
            ->orderByDesc('as_of')->get()->groupBy('subject_id');
        $out = [];
        foreach ($assets as $a) {
            $mine = $vals[$a->id] ?? collect();
            foreach (self::PURPOSES as $purpose) {
                if ($v = $mine->firstWhere('purpose', $purpose)) {
                    $out[$a->id] = [Dec::norm($v->value), $purpose === 'market' ? 'market value' : "{$purpose} appraisal"];

                    continue 2;
                }
            }
            if ($a->cost !== null) {
                // An asset's cost is what was paid for the whole record (all bottles, the full set).
                $out[$a->id] = [Dec::norm($a->cost), 'cost'];
            }
        }

        return $out;
    }
}
