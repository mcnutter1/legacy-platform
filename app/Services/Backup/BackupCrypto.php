<?php

namespace App\Services\Backup;

use RuntimeException;

/** Streaming XChaCha20-Poly1305 (libsodium secretstream) for snapshot files; tampering or truncation fails decryption. */
final class BackupCrypto
{
    private const MAGIC = "MLB1";

    private const CHUNK = 1048576;

    public static function encryptFile(string $src, string $dst, string $key, string $ad): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $in = fopen($src, 'rb');
        $out = fopen($dst, 'wb');
        fwrite($out, self::MAGIC.$header);
        $first = true;
        do {
            $chunk = (string) fread($in, self::CHUNK);
            $last = feof($in);
            $c = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, $first ? $ad : '',
                $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            fwrite($out, pack('N', strlen($c)).$c);
            $first = false;
        } while (! $last);
        fclose($in);
        fclose($out);
    }

    public static function decryptFile(string $src, string $dst, string $key, string $ad): void
    {
        $in = fopen($src, 'rb');
        $out = fopen($dst, 'wb');
        try {
            if (fread($in, 4) !== self::MAGIC) {
                throw new RuntimeException('Not a snapshot file');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull((string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
            $first = true;
            $final = false;
            while (! $final && ($len = fread($in, 4)) !== false && strlen($len) === 4) {
                $n = unpack('N', $len)[1];
                $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, (string) fread($in, $n), $first ? $ad : '');
                if ($res === false) {
                    throw new RuntimeException('Snapshot integrity check failed');
                }
                fwrite($out, $res[0]);
                $final = $res[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                $first = false;
            }
            if (! $final) {
                throw new RuntimeException('Snapshot file is truncated');
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }
}
