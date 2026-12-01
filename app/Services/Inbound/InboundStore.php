<?php

namespace App\Services\Inbound;

use Aws\Credentials\CredentialProvider;
use Aws\S3\S3Client;
use Aws\Sqs\SqsClient;

/** Where SES leaves raw messages and their notifications: S3 + SQS in production, a local folder in dev/tests. */
final class InboundStore
{
    public static function configured(): bool
    {
        return config('legacy.inbound.driver') === 'local' || (config('legacy.inbound.queue_url') && config('legacy.inbound.bucket'));
    }

    /** Copy the raw message to a local file. */
    public function download(string $bucket, string $key, string $path): void
    {
        if (config('legacy.inbound.driver') === 'local') {
            $src = rtrim((string) config('legacy.inbound.local_path'), '/').'/'.basename($key);
            if (! is_file($src)) {
                throw new \RuntimeException('Raw message not found.');
            }
            copy($src, $path);

            return;
        }
        if ($bucket !== config('legacy.inbound.bucket')) {
            throw new \RuntimeException('Message is not in the inbound bucket.');
        }
        $this->s3()->getObject(['Bucket' => $bucket, 'Key' => $key, 'SaveAs' => $path]);
    }

    /** @return list<array{body: string, receipt: string}> */
    public function receive(int $wait = 10): array
    {
        $r = $this->sqs()->receiveMessage(['QueueUrl' => config('legacy.inbound.queue_url'), 'MaxNumberOfMessages' => 10, 'WaitTimeSeconds' => $wait, 'VisibilityTimeout' => 300]);

        return array_map(fn ($m) => ['body' => (string) $m['Body'], 'receipt' => (string) $m['ReceiptHandle']], $r->get('Messages') ?? []);
    }

    public function delete(string $receipt): void
    {
        $this->sqs()->deleteMessage(['QueueUrl' => config('legacy.inbound.queue_url'), 'ReceiptHandle' => $receipt]);
    }

    private function credentials(): callable
    {
        return CredentialProvider::memoize(CredentialProvider::chain(CredentialProvider::env(), CredentialProvider::instanceProfile(['timeout' => 2, 'retries' => 2])));
    }

    private function s3(): S3Client
    {
        return new S3Client(['region' => config('legacy.inbound.region'), 'version' => '2006-03-01', 'credentials' => $this->credentials(),
            'http' => ['connect_timeout' => 10, 'timeout' => 120], 'retries' => 3]);
    }

    private function sqs(): SqsClient
    {
        return new SqsClient(['region' => config('legacy.inbound.region'), 'version' => '2012-11-05', 'credentials' => $this->credentials(),
            'http' => ['connect_timeout' => 10, 'timeout' => 30], 'retries' => 3]);
    }
}
