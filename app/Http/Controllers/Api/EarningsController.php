<?php

namespace App\Http\Controllers\Api;

use App\Services\EarningsOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EarningsController extends ApiController
{
    public function overview(Request $r): JsonResponse
    {
        $year = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));

        return $this->ok((new EarningsOverviewService($this->ctx()))->build($year, $r->query('unit') ? (string) $r->query('unit') : null));
    }

    /** Each calculation of the year's return with headline figures and the inputs that changed since the one before. */
    public function changes(Request $r): JsonResponse
    {
        $year = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));
        $units = $this->ctx()->constrain(DB::table('tax_units'), 'tax', 'read', 'tax_year')->where('tax_year', $year)->whereNull('archived_at')->orderBy('tax_year');
        $unit = ($r->query('unit') ? (clone $units)->where('id', (string) $r->query('unit'))->first() : null) ?? $units->first();

        return $this->ok(['unit_id' => $unit?->id, 'runs' => $unit ? (new EarningsOverviewService($this->ctx()))->changes($unit->id) : []]);
    }

    /** Latest calculation (or the return as filed) for each tax year. */
    public function history(): JsonResponse
    {
        return $this->ok(['years' => (new EarningsOverviewService($this->ctx()))->yearHistory()]);
    }
}
