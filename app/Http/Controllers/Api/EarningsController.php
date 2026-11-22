<?php

namespace App\Http\Controllers\Api;

use App\Services\EarningsOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EarningsController extends ApiController
{
    public function overview(Request $r): JsonResponse
    {
        $year = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));

        return $this->ok((new EarningsOverviewService($this->ctx()))->build($year, $r->query('unit') ? (string) $r->query('unit') : null));
    }
}
