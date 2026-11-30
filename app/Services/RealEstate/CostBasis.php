<?php

namespace App\Services\RealEstate;

use App\Resources\ResourceService;
use App\Services\NetWorthService;
use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Adjusted cost basis of a property (IRS Pub. 551/523): purchase price + closing costs + capital improvements still
 * in place, less depreciation allowed on a rental (through the last full year). Compared with the current value for
 * the gain that a sale today would realize. A primary residence notes the §121 exclusion; it is not applied here.
 */
final class CostBasis
{
    private const DEPRECIABLE = ['rental_ltr', 'rental_str', 'mixed', 'commercial'];

    public function __construct(private readonly AccessContext $ctx) {}

    public function for(string $propertyId): array
    {
        $p = DB::table('properties')->find((new ResourceService($this->ctx))->find('properties', $propertyId)->id);
        $rows = $this->ctx->constrain(DB::table('property_improvements'), 'real_estate', 'read')->where('property_id', $p->id)->whereNull('archived_at')
            ->orderBy('placed_in_service_on')->get(['id', 'cost', 'project', 'disposed_on']);
        $improvements = '0';
        $disposed = '0';
        $projects = [];
        foreach ($rows as $r) {
            $cost = Dec::norm($r->cost);
            if ($r->disposed_on) {
                $disposed = Dec::add($disposed, $cost);

                continue;
            }
            $improvements = Dec::add($improvements, $cost);
            $key = trim((string) $r->project) ?: null;
            $projects[$key ?? ''] ??= ['project' => $key, 'count' => 0, 'total' => '0'];
            $projects[$key ?? '']['count']++;
            $projects[$key ?? '']['total'] = Dec::add($projects[$key ?? '']['total'], $cost);
        }
        $depYear = (int) now()->year - 1;
        $depreciation = '0';
        if (in_array($p->kind, self::DEPRECIABLE, true) || $p->placed_in_service_on) {
            foreach (Depreciation::forYear($p, $depYear)['components'] as $c) {
                $depreciation = Dec::add($depreciation, $c['accumulated']);
            }
        }
        $purchase = $p->purchase_price !== null ? Dec::norm($p->purchase_price) : null;
        $closing = $p->closing_costs !== null ? Dec::norm($p->closing_costs) : null;
        $adjusted = $purchase !== null ? Dec::sub(Dec::add(Dec::add($purchase, $closing ?? '0'), $improvements), $depreciation) : null;
        [$value, $method, $asOf] = app(NetWorthService::class)->valuation('property', $p->id, now()->toDateString());

        return [
            'property_id' => $p->id,
            'purchase_price' => $purchase !== null ? Dec::round($purchase, 2) : null,
            'closing_costs' => $closing !== null ? Dec::round($closing, 2) : null,
            'improvements' => Dec::round($improvements, 2),
            'improvement_count' => $rows->whereNull('disposed_on')->count(),
            'disposed_improvements' => Dec::round($disposed, 2),
            'projects' => array_map(fn ($g) => ['project' => $g['project'], 'count' => $g['count'], 'total' => Dec::round($g['total'], 2)], array_values($projects)),
            'depreciation' => Dec::round($depreciation, 2), 'depreciation_through' => $depYear,
            'adjusted_basis' => $adjusted !== null ? Dec::round($adjusted, 2) : null,
            'value' => $value !== null ? Dec::round($value, 2) : null, 'value_method' => $method, 'value_as_of' => $asOf,
            'gain' => $adjusted !== null && $value !== null ? Dec::round(Dec::sub($value, $adjusted), 2) : null,
            'primary_residence' => $p->kind === 'primary',
            'missing' => array_values(array_filter([$purchase === null ? 'purchase_price' : null, $closing === null ? 'closing_costs' : null])),
        ];
    }
}
