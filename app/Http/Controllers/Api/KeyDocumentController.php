<?php

namespace App\Http\Controllers\Api;

use App\Services\KeyDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class KeyDocumentController extends ApiController
{
    public function renew(Request $r, string $type, string $id): JsonResponse
    {
        $row = KeyDocuments::renew($this->ctx(), $type, $id, $r->all(), $this->ifMatch($r));
        $rs = new \App\Resources\ResourceService($this->ctx());

        return $this->ok($rs->present($rs->definition($type), $row));
    }
}
