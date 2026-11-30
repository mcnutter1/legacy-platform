<?php

namespace App\Services\Mcp;

use App\Jobs\JobService;
use App\Models\Membership;
use App\Models\User;
use App\Services\Documents\ExtractionService;
use App\Services\VaultService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-time upload URLs for connected assistants: the file goes straight from the assistant's sandbox to the vault
 * (curl PUT of the raw bytes), so it never has to be retyped as base64 into a tool call. The URL is a single-use,
 * short-lived capability bound to the member, the connected app and what the file is for; the SHA-256 the assistant
 * computed is checked on arrival so it knows exactly what was received.
 */
final class AssistantUploads
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    private const TTL_MINUTES = 60;

    /** @param array{kind:'document'|'paystub'|'paystub_copy', scope_id:string, filename?:string, title?:string, doc_type?:string, tax_year?:int|null, employment_id?:string, extraction_id?:string} $meta */
    public static function create(AccessContext $ctx, array $meta, ?string $sha256 = null, ?int $bytes = null): array
    {
        if ($sha256 !== null && ! preg_match('/^[a-f0-9]{64}$/', $sha256 = strtolower($sha256))) {
            throw new ApiError('validation_failed', 'sha256 must be the 64-character hex SHA-256 of the file.', 422, ['errors' => [['field' => 'sha256', 'code' => 'format', 'message' => '64 hex characters']]]);
        }
        if ($bytes !== null && ($bytes < 1 || $bytes > self::MAX_BYTES)) {
            throw new ApiError('validation_failed', 'The file must be between 1 byte and 10 MB.', 422, ['errors' => [['field' => 'bytes', 'code' => 'size', 'message' => 'max 10 MB']]]);
        }
        $token = Str::random(48);
        DB::table('upload_links')->insert(['token_hash' => hash('sha256', $token), 'workspace_id' => $ctx->workspace->id, 'membership_id' => $ctx->membership->id,
            'purpose' => 'assistant_upload', 'context' => json_encode($meta + ['sha256' => $sha256, 'bytes' => $bytes, 'client' => $ctx->clientId,
                'domains' => $ctx->tokenDomains, 'actions' => $ctx->tokenActions]),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES), 'created_at' => now(), 'updated_at' => now()]);
        $url = url('/upload/'.$token);

        return ['upload_url' => $url, 'method' => 'PUT', 'expires_in_minutes' => self::TTL_MINUTES, 'max_bytes' => self::MAX_BYTES,
            'curl' => 'curl -sS --fail-with-body -X PUT -H "Content-Type: application/octet-stream"'.($sha256 ? ' -H "X-Content-SHA256: '.$sha256.'"' : ' -H "X-Content-SHA256: $(sha256sum FILE | cut -d\' \' -f1)"')
                .' --data-binary @FILE '.$url,
            'how' => 'From your code sandbox, send the raw file bytes (not base64) with the curl command above, replacing FILE with the file path. The response reports the SHA-256 and size received; '
                .'a mismatch is rejected and the URL stays usable for a retry.',
            'if_network_blocked' => 'If curl cannot reach '.parse_url($url, PHP_URL_HOST).' (sandbox egress blocked), do NOT give up and do not retype the whole file: '
                .'1) shrink it first if large (e.g. render the page as a grayscale JPEG ~1000 px wide); 2) in the sandbox split the raw bytes into chunks of at most 6000 bytes and print, '
                .'for each chunk, its base64 and the SHA-256 of the chunk bytes; 3) call send_upload_chunk once per chunk with upload_url, index, total, data_base64 and chunk_sha256. '
                .'A corrupted chunk is rejected on its own; re-send only that one. The last chunk stores the file and returns document_id. Also suggest the user allow this domain for code execution.'];
    }

    public const MAX_CHUNK_BYTES = 12000;

    /**
     * Fallback when the assistant's sandbox cannot reach this host: the same upload URL filled through tool calls in small
     * chunks, each checked against its own SHA-256 so a mistyped chunk is caught and re-sent on its own. Chunks are held
     * encrypted in the cache until the last one arrives, then the whole file goes through receive() as if PUT.
     */
    public static function chunk(AccessContext $ctx, string $token, int $index, int $total, string $base64, string $chunkSha): array
    {
        $token = basename(trim($token));
        $link = preg_match('/^[A-Za-z0-9]{48}$/', $token) ? DB::table('upload_links')->where('token_hash', hash('sha256', $token))->where('purpose', 'assistant_upload')->first() : null;
        $c = $link ? (json_decode((string) $link->context, true) ?: []) : [];
        if (! $link || $link->used_at || now()->greaterThan($link->expires_at) || $link->membership_id !== $ctx->membership->id || ($c['client'] ?? null) !== $ctx->clientId) {
            throw ApiError::notFound('Unknown, used or expired upload; ask for a new upload URL.');
        }
        $fail = fn (string $field, string $code, string $message, array $extra = []) => throw new ApiError('validation_failed', $message, 422, ['errors' => [['field' => $field, 'code' => $code, 'message' => $message]]] + $extra);
        if ($total < 1 || $total > (int) ceil(self::MAX_BYTES / 1000) || $index < 0 || $index >= $total) {
            $fail('index', 'out_of_range', 'index must be 0..total-1.');
        }
        $bytes = base64_decode(preg_replace('/\s+/', '', $base64), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_CHUNK_BYTES) {
            $fail('data_base64', 'invalid_base64', 'Each chunk must be valid base64 of at most '.self::MAX_CHUNK_BYTES.' bytes.');
        }
        $sha = hash('sha256', $bytes);
        if (! hash_equals(strtolower($chunkSha), $sha)) {
            $fail('data_base64', 'checksum_mismatch', "Chunk {$index} arrived corrupted (received {$sha}, ".strlen($bytes).' bytes). Re-send just this chunk.', ['received_sha256' => $sha, 'received_bytes' => strlen($bytes)]);
        }
        $key = 'upload-chunk:'.$link->token_hash;
        $parts = Cache::get($key, []);
        if (($parts['total'] ?? $total) !== $total) {
            $fail('total', 'changed', 'total differs from earlier chunks; keep the same split.');
        }
        $parts['total'] = $total;
        $parts['chunks'][$index] = Crypt::encryptString(base64_encode($bytes));
        Cache::put($key, $parts, \Illuminate\Support\Carbon::parse($link->expires_at));
        $missing = array_values(array_diff(range(0, $total - 1), array_keys($parts['chunks'])));
        if ($missing) {
            return ['status' => 'chunk_received', 'index' => $index, 'received' => $total - count($missing), 'total' => $total, 'missing' => $missing];
        }
        ksort($parts['chunks']);
        $file = implode('', array_map(fn ($e) => base64_decode(Crypt::decryptString($e)), $parts['chunks']));
        [$status, $body] = self::receive($token, $file, null);
        if ($status === 201 || ($body['error'] ?? '') !== 'checksum_mismatch') {
            Cache::forget($key);
        }
        if ($status !== 201) {
            throw new ApiError((string) ($body['error'] ?? 'upload_failed'), (string) ($body['message'] ?? 'Upload failed.'), $status, array_diff_key($body, ['ok' => 1, 'error' => 1, 'message' => 1]));
        }

        return ['status' => 'uploaded'] + array_diff_key($body, ['ok' => 1]);
    }

    /** Store the bytes PUT to an upload URL. Returns [status, body]. */
    public static function receive(string $token, string $bytes, ?string $claimedSha): array
    {
        $link = DB::table('upload_links')->where('token_hash', hash('sha256', $token))->where('purpose', 'assistant_upload')->first();
        if (! $link || $link->used_at || now()->greaterThan($link->expires_at)) {
            return [404, ['ok' => false, 'error' => 'not_found', 'message' => 'This upload URL is unknown, used or expired. Ask for a new one.']];
        }
        $c = json_decode((string) $link->context, true) ?: [];
        $client = $c['client'] ?? null;
        $m = Membership::find($link->membership_id);
        $u = $m ? User::find($m->user_id) : null;
        // Revoking the connected app (or suspending the member) cancels its pending uploads.
        $live = $client === null || (DB::table('oauth_clients')->where('client_id', $client)->whereNull('disabled_at')->exists()
            && DB::table('oauth_tokens')->where('client_id', $client)->where('membership_id', $link->membership_id)->whereNull('revoked_at')->where('expires_at', '>', now())->exists());
        if (! $m || ! $u || ! $m->isActive() || $u->disabled_at || ! $live) {
            return [404, ['ok' => false, 'error' => 'not_found', 'message' => 'This upload URL is no longer valid.']];
        }
        $sha = hash('sha256', $bytes);
        $expected = $c['sha256'] ?? (is_string($claimedSha) && preg_match('/^[a-fA-F0-9]{64}$/', $claimedSha) ? strtolower($claimedSha) : null);
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return [413, ['ok' => false, 'error' => 'size', 'message' => 'The file must be between 1 byte and 10 MB.', 'received_bytes' => strlen($bytes)]];
        }
        if ($expected && ! hash_equals($expected, $sha) || (! empty($c['bytes']) && (int) $c['bytes'] !== strlen($bytes))) {
            return [422, ['ok' => false, 'error' => 'checksum_mismatch', 'message' => 'The bytes received do not match the SHA-256/size you gave; nothing was stored. Re-send the original file (raw bytes, not base64).',
                'received_sha256' => $sha, 'received_bytes' => strlen($bytes), 'expected_sha256' => $expected]];
        }
        $ctx = new AccessContext($u, $m->workspace, $m, $client ? 'oauth' : 'user', $c['domains'] ?? null, $c['actions'] ?? null, $client);
        app()->instance(AccessContext::class, $ctx);
        if (! $ctx->can('vault', 'write', (string) $c['scope_id'])) {
            return [404, ['ok' => false, 'error' => 'not_found', 'message' => 'This upload URL is no longer valid.']];
        }
        if (DB::table('upload_links')->where('token_hash', $link->token_hash)->whereNull('used_at')->update(['used_at' => now()]) !== 1) {
            return [409, ['ok' => false, 'error' => 'used', 'message' => 'This upload URL was already used.']];
        }
        try {
            $stored = DB::transaction(fn () => app(VaultService::class)->store($ctx, $bytes, ['scope_id' => $c['scope_id'], 'filename' => basename((string) ($c['filename'] ?? 'document')) ?: 'document',
                'title' => mb_substr((string) ($c['title'] ?? 'Document from '.($client ?? 'assistant')), 0, 200), 'doc_type' => (string) ($c['doc_type'] ?? 'other'),
                'tax_year' => $c['tax_year'] ?? null, 'origin' => 'mcp']));
        } catch (ApiError $e) {
            if (! empty($e->details['duplicate_document_id'])) {
                $stored = ['document_id' => $e->details['duplicate_document_id'], 'version_id' => DB::table('document_versions')->where('document_id', $e->details['duplicate_document_id'])->orderByDesc('created_at')->value('id'), 'status' => 'already_in_vault'];
            } else {
                DB::table('upload_links')->where('token_hash', $link->token_hash)->update(['used_at' => null]);

                return [422, ['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()]];
            }
        }
        $attached = null;
        if (($c['kind'] ?? '') === 'paystub_copy' && ! empty($c['extraction_id'])) {
            app(ExtractionService::class)->attachCopy((string) $c['extraction_id'], $stored);
            $attached = ['type' => 'paystub_draft', 'id' => $c['extraction_id']];
        } elseif (($c['kind'] ?? '') === 'paystub' && ! empty($c['employment_id'])) {
            app(JobService::class)->enqueue($ctx, 'document.extract', ['document_id' => $stored['document_id'], 'schema' => 'paystub', 'employment_id' => $c['employment_id'],
                'client_provenance' => 'mcp:'.$client], 'document', $stored['document_id'], (string) $c['scope_id'], 120);
            $attached = ['type' => 'paystub_extraction', 'id' => $stored['document_id']];
        }
        DB::table('upload_links')->where('token_hash', $link->token_hash)->update(['draft_id' => $stored['document_id'], 'updated_at' => now()]);
        Audit::log('mcp.file_uploaded', 'document', $stored['document_id'], ['client' => $client, 'kind' => $c['kind'] ?? 'document', 'bytes' => strlen($bytes)], scopeId: (string) $c['scope_id']);

        return [201, ['ok' => true, 'document_id' => $stored['document_id'], 'status' => $stored['status'] ?? 'quarantined', 'sha256' => $sha, 'bytes' => strlen($bytes),
            'attached_to' => $attached, 'note' => 'Stored and quarantined until the virus scan passes.'.(($c['kind'] ?? 'document') === 'document' ? ' Pass document_id in attach_document_ids on propose_record_change.' : '')]];
    }
}
