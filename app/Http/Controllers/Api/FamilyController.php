<?php

namespace App\Http\Controllers\Api;

use App\Services\PeopleService;
use Illuminate\Http\JsonResponse;

final class FamilyController extends ApiController
{
    /** People and entities with readiness, document expirations and what needs attention. */
    public function overview(): JsonResponse
    {
        return $this->ok((new PeopleService($this->ctx()))->overview());
    }

    /** One person's profile: IDs and records, checklist, relations, money, jobs, insurance, estate roles, Social Security, college. */
    public function person(string $person): JsonResponse
    {
        return $this->ok((new PeopleService($this->ctx()))->person($person));
    }

    /** One entity: people and roles, ownership, accounts, policies, filings, trust terms and documents. */
    public function entity(string $entity): JsonResponse
    {
        return $this->ok((new PeopleService($this->ctx()))->entity($entity));
    }
}
