<?php

namespace App\Http\Controllers\Api;

use App\Services\Inbound\InboundMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Imports › Email: the member's addresses and the messages sent to them. */
class InboxController extends ApiController
{
    public function addresses(InboundMail $mail): JsonResponse
    {
        return $this->ok(['domain' => InboundMail::domain(), 'enabled' => \App\Services\Inbound\InboundStore::configured(), 'addresses' => $mail->addresses($this->ctx())]);
    }

    public function updateAddress(Request $r, InboundMail $mail, string $address): JsonResponse
    {
        $d = $this->validated($r, ['allowed_senders' => 'sometimes|array|max:50', 'allowed_senders.*' => 'string|max:255', 'active' => 'sometimes|boolean']);

        return $this->ok($mail->updateAddress($this->ctx(), $address, $d, $this->ifMatch($r)));
    }

    public function index(Request $r, InboundMail $mail): JsonResponse
    {
        return $this->ok($mail->list($this->ctx(), $r->query('status') ? (string) $r->query('status') : 'open'));
    }

    public function show(InboundMail $mail, string $message): JsonResponse
    {
        return $this->ok($mail->show($this->ctx(), $message));
    }

    public function file(Request $r, InboundMail $mail, string $message): JsonResponse
    {
        $d = $this->validated($r, ['items' => 'present|array|max:25', 'items.*.attachment_id' => 'required|string|size:26', 'items.*.title' => 'nullable|string|max:255',
            'items.*.doc_type' => 'nullable|string|max:32', 'items.*.tax_year' => 'nullable|integer', 'items.*.subject_type' => 'nullable|string|max:32',
            'items.*.subject_id' => 'nullable|string|size:26', 'save_body' => 'sometimes|boolean']);
        if (! $d['items'] && empty($d['save_body'])) {
            throw new \App\Support\ApiError('validation_failed', 'Choose at least one attachment or the email text to file.', 422);
        }

        return $this->ok($mail->file($this->ctx(), $message, $d['items'], (bool) ($d['save_body'] ?? false)));
    }

    public function dismiss(InboundMail $mail, string $message): JsonResponse
    {
        return $this->ok($mail->dismiss($this->ctx(), $message));
    }

    public function release(Request $r, InboundMail $mail, string $message): JsonResponse
    {
        return $this->ok($mail->release($this->ctx(), $message, (bool) $r->boolean('allow_sender')));
    }

    public function discard(InboundMail $mail, string $attachment): JsonResponse
    {
        return $this->ok($mail->discardAttachment($this->ctx(), $attachment));
    }
}
