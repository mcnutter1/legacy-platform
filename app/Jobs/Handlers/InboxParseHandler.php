<?php

namespace App\Jobs\Handlers;

use App\Jobs\JobHandler;
use App\Jobs\JobService;
use App\Jobs\RunnerFailed;
use App\Models\ComputeJob;
use App\Services\Filings\FilingConfirmations;
use App\Services\Inbound\InboundStore;
use App\Services\VaultService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Confidential;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Parse an emailed import (raw MIME from S3) in the runner; hold its attachments in the vault until filed. */
class InboxParseHandler implements JobHandler
{
    public function authorization(ComputeJob $job): array
    {
        return [['vault', 'write', $job->scope_id]];
    }

    public function runnerType(): ?string
    {
        return 'mail.parse';
    }

    public function prepare(ComputeJob $job, AccessContext $ctx): array
    {
        $m = $this->message($job, $ctx);
        $dir = (string) JobService::$currentWorkDir;
        $path = $dir.'/message.eml';
        try {
            app(InboundStore::class)->download((string) (json_decode((string) $m->verdicts, true)['bucket'] ?? config('legacy.inbound.bucket')), $m->s3_key, $path);
        } catch (\Throwable $e) {
            report($e);
            throw new RunnerFailed('Could not fetch the stored message', true);
        }

        return ['file_path' => $path, 'max_attachment_bytes' => (int) config('legacy.vault.max_bytes'), 'max_attachments' => (int) config('legacy.inbound.max_attachments'),
            'max_text_chars' => 200000];
    }

    public function commit(ComputeJob $job, AccessContext $ctx, array $result): array
    {
        $m = $this->message($job, $ctx);
        if ($m->status !== 'processing') {
            return ['status' => $m->status, 'note' => 'already parsed'];
        }
        $dir = realpath((string) JobService::$currentWorkDir) ?: throw new RunnerFailed('Job directory missing', false);
        $vault = app(VaultService::class);
        $stored = 0;
        $atts = array_slice((array) ($result['attachments'] ?? []), 0, (int) config('legacy.inbound.max_attachments'));
        foreach ($atts as $a) {
            $name = mb_substr(basename(str_replace('\\', '/', (string) ($a['filename'] ?? 'attachment'))), 0, 200) ?: 'attachment';
            $row = ['id' => (string) Str::ulid(), 'workspace_id' => $m->workspace_id, 'scope_id' => $m->scope_id, 'message_id' => $m->id, 'filename' => $name,
                'mime' => mb_substr((string) ($a['mime'] ?? ''), 0, 128) ?: null, 'size_bytes' => max(0, (int) ($a['size'] ?? 0)), 'sha256' => null, 'document_id' => null,
                'status' => 'pending', 'note' => null, 'created_at' => now(), 'updated_at' => now()];
            if (($a['status'] ?? 'ok') !== 'ok') {
                DB::table('inbound_attachments')->insert(['status' => 'too_large', 'note' => 'Larger than the vault limit; not stored.'] + $row);

                continue;
            }
            $file = realpath($dir.'/'.basename((string) ($a['path'] ?? '')));
            if (! $file || ! str_starts_with($file, $dir.DIRECTORY_SEPARATOR) || ! is_file($file)) {
                throw new RunnerFailed('Attachment file missing from the job directory', false);
            }
            $bytes = (string) file_get_contents($file);
            if (! hash_equals((string) ($a['sha256'] ?? ''), hash('sha256', $bytes)) || strlen($bytes) !== (int) $a['size']) {
                throw new RunnerFailed('Attachment checksum mismatch', false);
            }
            $row['sha256'] = hash('sha256', $bytes);
            try {
                $doc = $vault->store($ctx, $bytes, ['scope_id' => $m->scope_id, 'filename' => $name, 'title' => mb_substr(pathinfo($name, PATHINFO_FILENAME) ?: $name, 0, 200),
                    'doc_type' => $this->guessType($name), 'origin' => 'email']);
                DB::table('documents')->where('id', $doc['document_id'])->update(['inbox_pending' => true]);
                $row['document_id'] = $doc['document_id'];
                $stored++;
            } catch (ApiError $e) {
                if (! empty($e->details['duplicate_document_id'])) {
                    $row = ['document_id' => $e->details['duplicate_document_id'], 'note' => 'Already in the vault; filing links the existing copy.'] + $row;
                } elseif (in_array($e->errorCode, ['file_type', 'file_rejected', 'file_size'], true)) {
                    $row = ['status' => 'unsupported', 'note' => mb_substr($e->getMessage(), 0, 300)] + $row;
                } elseif ($e->errorCode === 'conflict') {
                    $row = ['status' => 'unsupported', 'note' => 'Already in the vault in a scope you cannot file to.'] + $row;
                } else {
                    throw $e;
                }
            }
            DB::table('inbound_attachments')->insert($row);
        }
        $from = $result['from'] ?? [];
        $subject = (string) ($result['subject'] ?? '');
        DB::table('inbound_messages')->where('id', $m->id)->update([
            'body_text' => Confidential::seal(mb_substr((string) ($result['text'] ?? ''), 0, 200000)),
            'subject' => $subject !== '' ? Confidential::seal(mb_substr($subject, 0, 998)) : $m->subject,
            'from_name' => $m->from_name ?? (isset($from['name']) ? mb_substr((string) $from['name'], 0, 255) : null),
            'message_id_header' => isset($result['message_id']) ? mb_substr((string) $result['message_id'], 0, 255) : null,
            'size_bytes' => isset($result['size']) ? (int) $result['size'] : null, 'attachment_count' => count($atts),
            'status' => $m->trusted ? 'new' : 'held', 'updated_at' => now(),
        ]);

        // An agency's emailed confirmation closes the filing it confirms.
        $filing = null;
        try {
            $filing = (new FilingConfirmations($ctx))->match($m->id)['status'] ?? null;
        } catch (\Throwable $e) {
            report($e);
        }

        return ['message_id' => $m->id, 'attachments' => count($atts), 'stored' => $stored, 'filing' => $filing];
    }

    public function onFailure(ComputeJob $job): void
    {
        DB::table('inbound_messages')->where('workspace_id', $job->workspace_id)->where('id', (string) ($job->params['message_id'] ?? ''))->where('status', 'processing')
            ->update(['status' => 'failed', 'error' => mb_substr((string) $job->error, 0, 500), 'updated_at' => now()]);
    }

    private function message(ComputeJob $job, AccessContext $ctx): object
    {
        $m = DB::table('inbound_messages')->where('workspace_id', $ctx->workspace->id)->where('id', (string) ($job->params['message_id'] ?? ''))->first();
        if (! $m) {
            throw new ApiError('not_found', 'Message not found.', 404);
        }

        return $m;
    }

    private function guessType(string $name): string
    {
        $n = strtolower($name);

        return match (true) {
            str_contains($n, 'invoice') => 'invoice',
            str_contains($n, 'receipt') => 'receipt',
            str_contains($n, 'statement') => 'statement',
            (bool) preg_match('/contract|agreement|proposal|estimate|quote/', $n) => 'contract',
            (bool) preg_match('/\.(jpe?g|png|heic|webp)$/', $n) => 'photo',
            default => 'other',
        };
    }
}
