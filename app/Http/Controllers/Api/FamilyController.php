<?php

namespace App\Http\Controllers\Api;

use App\Services\PeopleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    /** Add a relative (new or existing person) to someone, optionally to a co-parent too. */
    public function addRelative(Request $r): JsonResponse
    {
        $in = $this->validated($r, [
            'anchor_id' => ['required', 'ulid'],
            'relation' => ['required', 'in:spouse,domestic_partner,former_spouse,parent,child,stepparent,stepchild,sibling,grandparent,grandchild,guardian,ward,in_law,other'],
            'person_id' => ['nullable', 'ulid', 'required_without:person'],
            'person' => ['nullable', 'array', 'required_without:person_id'],
            'person.display_name' => ['required_with:person', 'string', 'max:255'],
            'person.legal_name' => ['nullable', 'string', 'max:255'],
            'person.birth_date' => ['nullable', 'date'],
            'person.email' => ['nullable', 'email', 'max:255'],
            'also_ids' => ['nullable', 'array', 'max:4'], 'also_ids.*' => ['ulid'],
        ]);

        return $this->ok((new PeopleService($this->ctx()))->addRelative($in), 201);
    }

    /** Advisors and contacts with where each is named. */
    public function contacts(): JsonResponse
    {
        return $this->ok((new PeopleService($this->ctx()))->contacts());
    }
}
