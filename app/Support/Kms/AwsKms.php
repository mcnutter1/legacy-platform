<?php

namespace App\Support\Kms;

use Aws\Credentials\CredentialProvider;
use Aws\Kms\KmsClient;
use RuntimeException;

/** AWS KMS with the instance role's credentials (IMDSv2); no access keys on disk. */
final class AwsKms implements Kms
{
    private ?KmsClient $client = null;

    public function __construct(private readonly string $keyId, private readonly string $region, private readonly int $timeout = 5) {}

    public static function make(): self
    {
        $key = (string) config('legacy.kms.key_id');
        if ($key === '') {
            throw new RuntimeException('KMS_KEY_ID is not set.');
        }

        return new self($key, (string) config('legacy.kms.region'), (int) config('legacy.kms.timeout', 5));
    }

    public function encrypt(string $plaintext, array $context): string
    {
        $r = $this->client()->encrypt(['KeyId' => $this->keyId, 'Plaintext' => $plaintext, 'EncryptionContext' => $context]);

        return base64_encode((string) $r['CiphertextBlob']);
    }

    public function decrypt(string $blob, array $context): string
    {
        $r = $this->client()->decrypt(['KeyId' => $this->keyId, 'CiphertextBlob' => base64_decode($blob, true) ?: '', 'EncryptionContext' => $context]);

        return (string) $r['Plaintext'];
    }

    public function dataKey(array $context): array
    {
        $r = $this->client()->generateDataKey(['KeyId' => $this->keyId, 'KeySpec' => 'AES_256', 'EncryptionContext' => $context]);

        return [(string) $r['Plaintext'], base64_encode((string) $r['CiphertextBlob'])];
    }

    public function describe(): string
    {
        return 'aws-kms:'.$this->keyId;
    }

    private function client(): KmsClient
    {
        return $this->client ??= new KmsClient([
            'region' => $this->region, 'version' => '2014-11-01',
            'credentials' => CredentialProvider::memoize(CredentialProvider::chain(CredentialProvider::env(), CredentialProvider::instanceProfile(['timeout' => 2, 'retries' => 2]))),
            'http' => ['connect_timeout' => $this->timeout, 'timeout' => $this->timeout * 2],
            'retries' => 3,
        ]);
    }
}
