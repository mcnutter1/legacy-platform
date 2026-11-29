<?php

namespace App\Support\Kms;

/** Envelope-encryption operations against a key that never leaves the key service. Context is bound as additional data. */
interface Kms
{
    /** Encrypt a small secret (≤ 4 KB) under the master key; returns an opaque base64 blob. */
    public function encrypt(string $plaintext, array $context): string;

    public function decrypt(string $blob, array $context): string;

    /** A fresh 32-byte data key and its encrypted blob. @return array{0: string, 1: string} */
    public function dataKey(array $context): array;

    public function describe(): string;
}
