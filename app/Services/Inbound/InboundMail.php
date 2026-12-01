<?php

namespace App\Services\Inbound;

use App\Jobs\JobService;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\DocumentAttach;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Confidential;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Emailed imports. Each member gets an address per privacy scope they can file to (handle+workspace+scope@domain).
 * SES stores the raw message in S3 and notifies SQS; `legacy:tick inbound` turns each notification into an
 * inbound_messages row and an `inbox.parse` job that parses the MIME in the Python runner and holds the attachments
 * in the vault (inbox_pending) until the member files or dismisses them. Message text is data, never instructions.
 */
final class InboundMail
{
    public const STATUSES = ['processing', 'new', 'held', 'filed', 'dismissed', 'failed'];

    public static function domain(): string
    {
        return strtolower((string) config('legacy.inbound.domain'));
    }

    public static function slug(?string $s, int $max = 24): string
    {
        return trim(substr((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(Str::ascii((string) $s))), 0, $max), '-');
    }

    /** The member's addresses, created on first use for every scope they can add documents to. */
    public function addresses(AccessContext $ctx): array
    {
        $scopes = DB::table('scopes')->where('workspace_id', $ctx->workspace->id)->whereIn('id', $ctx->scopeIds('vault', 'write'))->whereNull('archived_at')->orderBy('name')->get();
        $have = DB::table('inbound_addresses')->where('workspace_id', $ctx->workspace->id)->where('membership_id', $ctx->membership->id)->whereNull('archived_at')->pluck('scope_id')->all();
        foreach ($scopes as $s) {
            if (! in_array($s->id, $have, true)) {
                $this->create($ctx, $s);
            }
        }

        return DB::table('inbound_addresses')->where('workspace_id', $ctx->workspace->id)->where('membership_id', $ctx->membership->id)->whereNull('archived_at')
            ->whereIn('scope_id', $scopes->pluck('id'))->orderBy('local_part')->get()
            ->map(fn ($a) => ['id' => $a->id, 'address' => $a->local_part.'@'.self::domain(), 'scope_id' => $a->scope_id, 'scope' => $scopes->firstWhere('id', $a->scope_id)?->name,
                'allowed_senders' => json_decode((string) $a->allowed_senders, true) ?: [], 'active' => (bool) $a->active, 'last_received_at' => $a->last_received_at,
                'edit_version' => (int) $a->edit_version])->values()->all();
    }

    private function create(AccessContext $ctx, object $scope): void
    {
        $u = $ctx->user;
        $handle = self::slug(strtok((string) $u->name, ' ') ?: '', 16) ?: self::slug(strstr((string) $u->email, '@', true) ?: '', 16) ?: 'member';
        $ws = self::slug(explode('-', (string) $ctx->workspace->slug)[0], 16) ?: self::slug($ctx->workspace->name, 16) ?: 'family';
        $sc = $scope->kind === 'private' ? 'personal' : (self::slug(strtok((string) $scope->name, ' ') ?: '', 16) ?: 'shared');
        $base = "{$handle}+{$ws}+{$sc}";
        $local = $base;
        for ($i = 2; DB::table('inbound_addresses')->where('local_part', $local)->exists(); $i++) {
            $local = "{$base}{$i}";
        }
        DB::table('inbound_addresses')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ctx->workspace->id, 'scope_id' => $scope->id,
            'membership_id' => $ctx->membership->id, 'local_part' => $local, 'allowed_senders' => json_encode(array_values(array_filter([strtolower((string) $u->email)]))),
            'active' => true, 'created_by' => $u->id, 'updated_by' => $u->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        Audit::log('inbound.address_created', 'inbound_address', $local, [], scopeId: $scope->id);
    }

    public function updateAddress(AccessContext $ctx, string $id, array $data, ?int $ifMatch): array
    {
        $a = DB::table('inbound_addresses')->where('workspace_id', $ctx->workspace->id)->where('membership_id', $ctx->membership->id)->where('id', $id)->whereNull('archived_at')->first()
            ?? throw ApiError::notFound();
        if ($ifMatch !== null && $ifMatch !== (int) $a->edit_version) {
            throw ApiError::conflict('This address changed since you opened it. Reload and try again.');
        }
        $upd = [];
        if (array_key_exists('allowed_senders', $data)) {
            $list = array_values(array_unique(array_map(fn ($s) => strtolower(trim((string) $s)), (array) $data['allowed_senders'])));
            foreach ($list as $s) {
                if (! filter_var($s, FILTER_VALIDATE_EMAIL) && ! preg_match('/^@[a-z0-9.-]+\.[a-z]{2,}$/', $s)) {
                    throw new ApiError('validation_failed', "Not an email address or @domain: {$s}", 422, ['allowed_senders' => ['invalid']]);
                }
            }
            $upd['allowed_senders'] = json_encode(array_slice($list, 0, 50));
        }
        if (array_key_exists('active', $data)) {
            $upd['active'] = (bool) $data['active'];
        }
        DB::table('inbound_addresses')->where('id', $a->id)->update($upd + ['updated_by' => $ctx->user->id, 'updated_at' => now(), 'edit_version' => $a->edit_version + 1]);
        Audit::log('inbound.address_updated', 'inbound_address', $a->id, ['fields' => array_keys($upd)], scopeId: $a->scope_id);

        return collect($this->addresses($ctx))->firstWhere('id', $a->id) ?? [];
    }

    /** Drain the SQS queue for up to $seconds. */
    public function poll(int $seconds = 50): array
    {
        if (! InboundStore::configured() || config('legacy.inbound.driver') === 'local') {
            return [];
        }
        $store = app(InboundStore::class);
        $deadline = time() + $seconds;
        $out = ['received' => 0, 'queued' => 0, 'skipped' => 0, 'retry' => 0];
        while (time() < $deadline) {
            $batch = $store->receive(min(10, max(1, $deadline - time())));
            if (! $batch) {
                break;
            }
            foreach ($batch as $m) {
                $out['received']++;
                try {
                    $res = $this->ingest(json_decode($m['body'], true) ?: []);
                    $out['queued'] += $res['queued'];
                    $out['skipped'] += $res['queued'] ? 0 : 1;
                    $store->delete($m['receipt']);
                } catch (\Throwable $e) {
                    // Left on the queue: it comes back after the visibility timeout, then to the dead-letter queue.
                    report($e);
                    $out['retry']++;
                }
            }
        }

        return $out;
    }

    /** One SES "Received" notification: a message row and a parse job per address it was sent to. */
    public function ingest(array $n): array
    {
        if (($n['Type'] ?? null) === 'Notification' && is_string($n['Message'] ?? null)) {
            $n = json_decode($n['Message'], true) ?: [];
        }
        if (($n['notificationType'] ?? null) !== 'Received') {
            return ['queued' => 0, 'reason' => 'not_a_message'];
        }
        $mail = (array) ($n['mail'] ?? []);
        $receipt = (array) ($n['receipt'] ?? []);
        $action = (array) ($receipt['action'] ?? []);
        $sesId = (string) ($mail['messageId'] ?? '');
        $key = (string) ($action['objectKey'] ?? '');
        if ($sesId === '' || $key === '' || ($action['type'] ?? '') !== 'S3') {
            return ['queued' => 0, 'reason' => 'no_stored_message'];
        }
        $v = fn (string $k) => strtoupper((string) ($receipt[$k]['status'] ?? 'GRAY'));
        $verdicts = ['spam' => $v('spamVerdict'), 'virus' => $v('virusVerdict'), 'spf' => $v('spfVerdict'), 'dkim' => $v('dkimVerdict'), 'dmarc' => $v('dmarcVerdict')];
        if ($verdicts['virus'] === 'FAIL') {
            Audit::log('inbound.rejected', 'inbound_message', $sesId, ['reason' => 'virus']);

            return ['queued' => 0, 'reason' => 'virus'];
        }
        $headers = (array) ($mail['commonHeaders'] ?? []);
        [$fromName, $fromAddr] = self::parseAddress((string) (($headers['from'] ?? [])[0] ?? $mail['source'] ?? ''));
        $queued = 0;
        $domain = self::domain();
        $locals = [];
        foreach ((array) ($receipt['recipients'] ?? []) as $r) {
            $r = strtolower(trim((string) $r));
            if (str_ends_with($r, '@'.$domain)) {
                $locals[] = substr($r, 0, -strlen('@'.$domain));
            }
        }
        foreach (array_unique($locals) as $local) {
            $addr = DB::table('inbound_addresses')->where('local_part', $local)->where('active', true)->whereNull('archived_at')->first();
            if (! $addr) {
                Audit::log('inbound.unknown_recipient', 'inbound_message', $sesId, ['local' => mb_substr($local, 0, 64)]);

                continue;
            }
            if (DB::table('inbound_messages')->where('ses_message_id', $sesId)->where('address_id', $addr->id)->exists()) {
                continue;
            }
            $ctx = $this->ownerContext($addr);
            if (! $ctx) {
                Audit::log('inbound.owner_unavailable', 'inbound_address', $addr->id, [], $addr->workspace_id);

                continue;
            }
            $allowed = self::senderAllowed($fromAddr, json_decode((string) $addr->allowed_senders, true) ?: []);
            $authentic = $verdicts['dmarc'] === 'PASS' || ($verdicts['dmarc'] !== 'FAIL' && $verdicts['dkim'] === 'PASS' && $verdicts['spf'] === 'PASS');
            $id = (string) Str::ulid();
            DB::table('inbound_messages')->insert([
                'id' => $id, 'workspace_id' => $addr->workspace_id, 'scope_id' => $addr->scope_id, 'address_id' => $addr->id, 'membership_id' => $addr->membership_id,
                'ses_message_id' => mb_substr($sesId, 0, 128), 's3_key' => mb_substr($key, 0, 255), 'from_address' => $fromAddr ? mb_substr($fromAddr, 0, 255) : null,
                'from_name' => $fromName !== null ? mb_substr($fromName, 0, 255) : null, 'subject' => Confidential::seal(mb_substr((string) ($headers['subject'] ?? ''), 0, 998)),
                'recipients' => json_encode(array_slice((array) ($receipt['recipients'] ?? []), 0, 20)), 'verdicts' => json_encode($verdicts + ['bucket' => (string) ($action['bucketName'] ?? '')]),
                'trusted' => $allowed && $authentic && $verdicts['spam'] !== 'FAIL', 'status' => 'processing',
                'received_at' => isset($mail['timestamp']) ? \Illuminate\Support\Carbon::parse((string) $mail['timestamp']) : now(),
                'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
            ]);
            DB::table('inbound_addresses')->where('id', $addr->id)->update(['last_received_at' => now()]);
            app(JobService::class)->enqueue($ctx, 'inbox.parse', ['message_id' => $id], 'inbound_message', $id, $addr->scope_id, 50);
            Audit::log('inbound.received', 'inbound_message', $id, ['trusted' => $allowed && $authentic, 'spam' => $verdicts['spam']], $addr->workspace_id, scopeId: $addr->scope_id);
            $queued++;
        }

        return ['queued' => $queued];
    }

    public static function senderAllowed(?string $from, array $allowed): bool
    {
        $from = strtolower((string) $from);
        if ($from === '') {
            return false;
        }
        foreach ($allowed as $a) {
            $a = strtolower((string) $a);
            if ($a === $from || (str_starts_with($a, '@') && str_ends_with($from, $a))) {
                return true;
            }
        }

        return false;
    }

    /** "Name <a@b.c>" → [name, address]. */
    public static function parseAddress(string $s): array
    {
        if (preg_match('/^\s*"?([^"<]*?)"?\s*<([^>]+)>\s*$/', $s, $m)) {
            return [trim($m[1]) !== '' ? trim($m[1]) : null, strtolower(trim($m[2]))];
        }

        return [null, filter_var(trim($s), FILTER_VALIDATE_EMAIL) ? strtolower(trim($s)) : null];
    }

    public function ownerContext(object $addr): ?AccessContext
    {
        $m = Membership::where('workspace_id', $addr->workspace_id)->find($addr->membership_id);
        $u = $m ? User::find($m->user_id) : null;
        if (! $m || ! $u || ! $m->isActive() || $u->disabled_at) {
            return null;
        }
        $ctx = new AccessContext($u, Workspace::findOrFail($addr->workspace_id), $m);

        return $ctx->can('vault', 'write', $addr->scope_id) ? $ctx : null;
    }

    // ---- Member actions ------------------------------------------------------------------------------------------

    private function visible(AccessContext $ctx, string $action = 'read')
    {
        return $ctx->constrain(DB::table('inbound_messages'), 'vault', $action)->whereNull('archived_at');
    }

    public function list(AccessContext $ctx, ?string $status, int $limit = 100): array
    {
        $q = $this->visible($ctx)->orderByDesc('received_at')->limit(max(1, min(200, $limit)));
        if ($status === 'open') {
            $q->whereIn('status', ['new', 'held', 'processing', 'failed']);
        } elseif ($status && in_array($status, self::STATUSES, true)) {
            $q->where('status', $status);
        }
        $rows = $q->get();
        $att = DB::table('inbound_attachments')->whereIn('message_id', $rows->pluck('id'))->get()->groupBy('message_id');

        return $rows->map(fn ($m) => $this->summary($m, $att[$m->id] ?? collect()))->values()->all();
    }

    private function summary(object $m, $attachments): array
    {
        return ['id' => $m->id, 'scope_id' => $m->scope_id, 'from_address' => $m->from_address, 'from_name' => $m->from_name, 'subject' => Confidential::open($m->subject),
            'received_at' => $m->received_at, 'status' => $m->status, 'trusted' => (bool) $m->trusted, 'attachment_count' => $attachments->count(),
            'pending_attachments' => $attachments->where('status', 'pending')->count(), 'to' => DB::table('inbound_addresses')->where('id', $m->address_id)->value('local_part').'@'.self::domain(),
            'edit_version' => (int) $m->edit_version];
    }

    public function find(AccessContext $ctx, string $id, string $action = 'read'): object
    {
        return (Str::isUlid($id) ? $this->visible($ctx, $action)->where('id', $id)->first() : null) ?? throw ApiError::notFound();
    }

    public function show(AccessContext $ctx, string $id): array
    {
        $m = $this->find($ctx, $id);
        $atts = DB::table('inbound_attachments')->where('message_id', $m->id)->orderBy('created_at')->get();
        $docs = DB::table('documents')->whereIn('id', $atts->pluck('document_id')->filter())->get()->keyBy('id');

        return $this->summary($m, $atts) + [
            'body_text' => Confidential::open($m->body_text), 'verdicts' => json_decode((string) $m->verdicts, true) ?: [], 'recipients' => json_decode((string) $m->recipients, true) ?: [],
            'message_id_header' => $m->message_id_header, 'size_bytes' => $m->size_bytes, 'error' => $m->error,
            'attachments' => $atts->map(fn ($a) => ['id' => $a->id, 'filename' => $a->filename, 'mime' => $a->mime, 'size_bytes' => (int) $a->size_bytes, 'status' => $a->status,
                'note' => $a->note, 'document_id' => $a->document_id, 'document_status' => $a->document_id ? ($docs[$a->document_id]->status ?? null) : null,
                'document_title' => $a->document_id ? ($docs[$a->document_id]->title ?? null) : null])->values()->all(),
        ];
    }

    /**
     * File attachments into the vault (title, type, year, optional record to link) and optionally the email text
     * itself; the message is marked filed once nothing is left pending.
     */
    public function file(AccessContext $ctx, string $id, array $items, bool $saveBody = false): array
    {
        $m = $this->find($ctx, $id, 'write');
        if (! in_array($m->status, ['new', 'held', 'filed'], true)) {
            throw ApiError::conflict('This message cannot be filed in its current state.');
        }
        $filed = [];
        DB::transaction(function () use ($ctx, $m, $items, $saveBody, &$filed) {
            foreach ($items as $it) {
                $a = DB::table('inbound_attachments')->where('message_id', $m->id)->where('id', (string) ($it['attachment_id'] ?? ''))->first();
                if (! $a || ! $a->document_id || ! in_array($a->status, ['pending', 'filed'], true)) {
                    throw new ApiError('validation_failed', 'An attachment to file is missing or cannot be stored.', 422);
                }
                $filed[] = $this->fileDocument($ctx, $a->document_id, $it);
                DB::table('inbound_attachments')->where('id', $a->id)->update(['status' => 'filed', 'updated_at' => now()]);
            }
            if ($saveBody) {
                // Not a header block: file sniffing would call "From:/Received:" text a mail message, which the vault refuses.
                $text = "Emailed import\nSent by: {$m->from_name} <{$m->from_address}>\nSubject line: ".Confidential::open($m->subject)."\nReceived on: {$m->received_at}\n\n".Confidential::open($m->body_text);
                $stored = app(\App\Services\VaultService::class)->store($ctx, $text, ['scope_id' => $m->scope_id, 'filename' => 'email.txt', 'origin' => 'email',
                    'title' => mb_substr('Email: '.(Confidential::open($m->subject) ?: '(no subject)'), 0, 200), 'doc_type' => 'correspondence', 'allow_duplicate' => true]);
                $filed[] = $this->fileDocument($ctx, $stored['document_id'], ['subject_type' => $items[0]['subject_type'] ?? null, 'subject_id' => $items[0]['subject_id'] ?? null]);
            }
            $left = DB::table('inbound_attachments')->where('message_id', $m->id)->where('status', 'pending')->count();
            DB::table('inbound_messages')->where('id', $m->id)->update(['status' => $left ? $m->status : 'filed', 'updated_at' => now(), 'edit_version' => $m->edit_version + 1]);
        });
        Audit::log('inbound.filed', 'inbound_message', $m->id, ['documents' => count($filed)], scopeId: $m->scope_id);

        return ['filed' => $filed, 'message' => $this->show($ctx, $m->id)];
    }

    private function fileDocument(AccessContext $ctx, string $docId, array $it): array
    {
        $doc = $ctx->constrain(DB::table('documents'), 'vault', 'write')->where('id', $docId)->first() ?? throw ApiError::notFound();
        $types = \App\Resources\Registry::field(\App\Resources\Registry::get('documents')['fields']['doc_type'])['values'];
        $upd = ['inbox_pending' => false, 'updated_at' => now(), 'updated_by' => $ctx->user->id];
        if (! empty($it['title'])) {
            $upd['title'] = mb_substr(trim((string) $it['title']), 0, 255);
        }
        if (! empty($it['doc_type'])) {
            in_array($it['doc_type'], $types, true) || throw new ApiError('validation_failed', 'Unknown document type.', 422, ['doc_type' => ['invalid']]);
            $upd['doc_type'] = $it['doc_type'];
        }
        if (isset($it['tax_year']) && $it['tax_year'] !== '' && $it['tax_year'] !== null) {
            $y = (int) $it['tax_year'];
            ($y >= 1950 && $y <= 2100) || throw new ApiError('validation_failed', 'Tax year is out of range.', 422, ['tax_year' => ['invalid']]);
            $upd['tax_year'] = $y;
        }
        DB::table('documents')->where('id', $doc->id)->update($upd + ['edit_version' => DB::raw('edit_version + 1')]);
        $linked = null;
        if (! empty($it['subject_type']) && ! empty($it['subject_id'])) {
            $type = \App\Resources\Registry::SUBJECT_MAP[(string) $it['subject_type']] ?? throw new ApiError('validation_failed', 'Unknown record type to link.', 422);
            $rec = (new \App\Resources\ResourceService($ctx))->find($type, (string) $it['subject_id']);
            DocumentAttach::attach($ctx, [$doc->id], $type, $rec->id);
            $linked = ['type' => (string) $it['subject_type'], 'id' => $rec->id];
        }

        return ['document_id' => $doc->id, 'title' => $upd['title'] ?? $doc->title, 'linked' => $linked];
    }

    public function discardAttachment(AccessContext $ctx, string $attachmentId): array
    {
        $a = DB::table('inbound_attachments')->where('workspace_id', $ctx->workspace->id)->where('id', $attachmentId)->first() ?? throw ApiError::notFound();
        $m = $this->find($ctx, $a->message_id, 'write');
        $this->archivePending($a);
        $left = DB::table('inbound_attachments')->where('message_id', $m->id)->where('status', 'pending')->count();
        if (! $left && in_array($m->status, ['new', 'held'], true) && DB::table('inbound_attachments')->where('message_id', $m->id)->where('status', 'filed')->exists()) {
            DB::table('inbound_messages')->where('id', $m->id)->update(['status' => 'filed', 'updated_at' => now()]);
        }

        return $this->show($ctx, $m->id);
    }

    private function archivePending(object $a): void
    {
        if ($a->status === 'pending' && $a->document_id) {
            DB::table('documents')->where('id', $a->document_id)->where('inbox_pending', true)->update(['archived_at' => now(), 'updated_at' => now()]);
        }
        if (in_array($a->status, ['pending'], true)) {
            DB::table('inbound_attachments')->where('id', $a->id)->update(['status' => 'discarded', 'updated_at' => now()]);
        }
    }

    /** Dismiss: unfiled attachments are archived (they stay in history); the message leaves the open list. */
    public function dismiss(AccessContext $ctx, string $id): array
    {
        $m = $this->find($ctx, $id, 'write');
        foreach (DB::table('inbound_attachments')->where('message_id', $m->id)->get() as $a) {
            $this->archivePending($a);
        }
        DB::table('inbound_messages')->where('id', $m->id)->update(['status' => 'dismissed', 'updated_at' => now(), 'edit_version' => $m->edit_version + 1]);
        Audit::log('inbound.dismissed', 'inbound_message', $m->id, [], scopeId: $m->scope_id);

        return $this->show($ctx, $m->id);
    }

    /** Release a held message; optionally always accept its sender on that address. */
    public function release(AccessContext $ctx, string $id, bool $allowSender): array
    {
        $m = $this->find($ctx, $id, 'write');
        if ($m->status !== 'held') {
            throw ApiError::conflict('Only held messages can be released.');
        }
        DB::table('inbound_messages')->where('id', $m->id)->update(['status' => 'new', 'updated_at' => now(), 'edit_version' => $m->edit_version + 1]);
        if ($allowSender && $m->from_address) {
            $addr = DB::table('inbound_addresses')->where('id', $m->address_id)->first();
            if ($addr && $addr->membership_id === $ctx->membership->id) {
                $list = json_decode((string) $addr->allowed_senders, true) ?: [];
                $list[] = strtolower($m->from_address);
                DB::table('inbound_addresses')->where('id', $addr->id)->update(['allowed_senders' => json_encode(array_values(array_unique($list))), 'updated_at' => now(),
                    'edit_version' => $addr->edit_version + 1]);
            }
        }
        Audit::log('inbound.released', 'inbound_message', $m->id, ['allow_sender' => $allowSender], scopeId: $m->scope_id);

        return $this->show($ctx, $m->id);
    }
}
