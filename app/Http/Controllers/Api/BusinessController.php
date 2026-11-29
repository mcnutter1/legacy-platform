<?php

namespace App\Http\Controllers\Api;

use App\Services\BusinessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BusinessController extends ApiController
{
    /** One business: the year's books, Schedule C view and P&L by month and by year. */
    public function show(Request $r, string $entity): JsonResponse
    {
        $y = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));

        return $this->ok((new BusinessService($this->ctx()))->show($entity, $y));
    }

    /** One rental property as a business: the year's Schedule E view, P&L by month and by year, and upcoming stays. */
    public function rental(Request $r, string $property): JsonResponse
    {
        $y = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));

        return $this->ok((new \App\Services\RentalService($this->ctx()))->show($property, $y));
    }
}
