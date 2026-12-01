<?php

namespace Tests;

use App\Jobs\JobService;
use App\Jobs\RunnerClient;
use App\Services\Inbound\InboundMail;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** Deliver a fake SES message through the local inbound driver and run the parse job. */
trait InboundMailHelpers
{
    protected function useLocalInbound(): string
    {
        $dir = storage_path('framework/testing/inbound-'.Str::random(6));
        File::ensureDirectoryExists($dir);
        config(['legacy.inbound.driver' => 'local', 'legacy.inbound.local_path' => $dir, 'legacy.inbound.domain' => 'legacy.example.test']);

        return $dir;
    }

    /** @param array<string, string> $attachments filename => contents */
    protected function deliverMail(string $to, string $from, string $subject, string $text, array $attachments = [], array $verdicts = []): array
    {
        $boundary = 'b'.Str::random(12);
        $eml = "From: Example Sender <{$from}>\r\nTo: {$to}\r\nSubject: {$subject}\r\nMessage-ID: <".Str::random(8)."@example.test>\r\nMIME-Version: 1.0\r\n"
            ."Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$text}\r\n";
        foreach ($attachments as $name => $body) {
            $eml .= "--{$boundary}\r\nContent-Type: text/csv; name=\"{$name}\"\r\nContent-Disposition: attachment; filename=\"{$name}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                .chunk_split(base64_encode($body))."\r\n";
        }
        $eml .= "--{$boundary}--\r\n";
        $key = Str::lower(Str::random(20));
        file_put_contents(config('legacy.inbound.local_path').'/'.$key, $eml);
        $v = fn ($k) => ['status' => $verdicts[$k] ?? 'PASS'];
        $res = app(InboundMail::class)->ingest(['notificationType' => 'Received',
            'mail' => ['messageId' => $key, 'timestamp' => now()->toIso8601String(), 'source' => $from, 'commonHeaders' => ['from' => ["Example Sender <{$from}>"], 'subject' => $subject]],
            'receipt' => ['recipients' => [$to], 'spamVerdict' => $v('spam'), 'virusVerdict' => $v('virus'), 'spfVerdict' => $v('spf'), 'dkimVerdict' => $v('dkim'), 'dmarcVerdict' => $v('dmarc'),
                'action' => ['type' => 'S3', 'bucketName' => 'local', 'objectKey' => 'inbound/'.$key]]]);
        $jobs = app(JobService::class);
        while ($job = $jobs->claim('interactive')) {
            $jobs->execute($job, app(RunnerClient::class));
        }

        return $res;
    }
}
