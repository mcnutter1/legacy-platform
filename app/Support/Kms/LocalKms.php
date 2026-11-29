<?php

namespace App\Support\Kms;

use RuntimeException;

/** Development and test stand-in for KMS: XChaCha20-Poly1305 under KMS_LOCAL_KEY, context bound as additional data. */
final class LocalKms implements Kms
{
    public function __construct(private readonly string $key) {}

    public static function make(): self
    {
        $k = base64_decode((string) config('legacy.kms.local_key'), true);
        if (! $k || strlen($k) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException('KMS_LOCAL_KEY must be a base64 32-byte key.');
        }

        return new self($k);
    }

    public function encrypt(string $plaintext, array $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return base64_encode('L1'.$nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, self::ad($context), $nonce, $this->key));
    }

    public function decrypt(string $blob, array $context): string
    {
        $raw = (string) base64_decode($blob, true);
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $out = str_starts_with($raw, 'L1') ? sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, 2 + $n), self::ad($context), substr($raw, 2, $n), $this->key) : false;
        if ($out === false) {
            throw new RuntimeException('Key decryption failed (wrong key or context).');
        }

        return $out;
    }

    public function dataKey(array $context): array
    {
        $k = random_bytes(32);

        return [$k, $this->encrypt($k, $context)];
    }

    public function describe(): string
    {
        return 'local';
    }

    private static function ad(array $context): string
    {
        ksort($context);

        return json_encode($context);
    }
}
