<?php

namespace App\Services\Backup;

use Aws\Credentials\CredentialProvider;
use Aws\S3\S3Client;

final class S3BackupStore extends BackupStore
{
    private S3Client $s3;

    public function __construct(private readonly string $bucket, private readonly string $prefix, string $region, private readonly ?string $kmsKeyId)
    {
        $this->s3 = new S3Client(['region' => $region, 'version' => '2006-03-01',
            'credentials' => CredentialProvider::memoize(CredentialProvider::chain(CredentialProvider::env(), CredentialProvider::instanceProfile(['timeout' => 2, 'retries' => 2]))),
            'http' => ['connect_timeout' => 10, 'timeout' => 300], 'retries' => 5]);
    }

    private function k(string $key): string
    {
        return ($this->prefix !== '' ? $this->prefix.'/' : '').ltrim($key, '/');
    }

    /** Server-side KMS encryption on top of our own; checksums are required for Object Lock buckets. */
    private function params(string $key): array
    {
        return ['Bucket' => $this->bucket, 'Key' => $this->k($key), 'ChecksumAlgorithm' => 'SHA256']
            + ($this->kmsKeyId ? ['ServerSideEncryption' => 'aws:kms', 'SSEKMSKeyId' => $this->kmsKeyId, 'BucketKeyEnabled' => true] : ['ServerSideEncryption' => 'AES256']);
    }

    public function put(string $key, string $localPath): void
    {
        $fh = fopen($localPath, 'rb');
        try {
            $this->s3->putObject($this->params($key) + ['Body' => $fh, 'ContentLength' => filesize($localPath)]);
        } finally {
            is_resource($fh) && fclose($fh);
        }
    }

    public function putString(string $key, string $body): void
    {
        $this->s3->putObject($this->params($key) + ['Body' => $body]);
    }

    public function get(string $key, string $localPath): void
    {
        $this->s3->getObject(['Bucket' => $this->bucket, 'Key' => $this->k($key), 'SaveAs' => $localPath, 'ChecksumMode' => 'ENABLED']);
    }

    public function getString(string $key): string
    {
        return (string) $this->s3->getObject(['Bucket' => $this->bucket, 'Key' => $this->k($key), 'ChecksumMode' => 'ENABLED'])['Body'];
    }

    public function exists(string $key): bool
    {
        return $this->s3->doesObjectExistV2($this->bucket, $this->k($key));
    }

    public function keys(string $prefix): iterable
    {
        $strip = strlen($this->k(''));
        foreach ($this->s3->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => $this->k($prefix)]) as $page) {
            foreach ($page['Contents'] ?? [] as $o) {
                yield substr((string) $o['Key'], $strip);
            }
        }
    }

    public function describe(): string
    {
        return 's3://'.$this->bucket.'/'.$this->prefix;
    }
}
