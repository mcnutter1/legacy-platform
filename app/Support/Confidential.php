<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Field-level encryption for confidential columns (Registry `confidential`). Values are sealed with the app encrypter
 * (AES-256-CBC + HMAC under APP_KEY, which KMS holds). Readers tolerate plaintext so columns can be sealed in place.
 */
final class Confidential
{
    public static function seal(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return $v === '' ? '' : null;
        }
        $v = (string) $v;

        return self::isSealed($v) ? $v : Crypt::encryptString($v);
    }

    public static function open(mixed $v): ?string
    {
        if ($v === null || ! is_string($v) || ! self::isSealed($v)) {
            return $v === null ? null : (string) $v;
        }
        try {
            return Crypt::decryptString($v);
        } catch (DecryptException) {
            return $v;
        }
    }

    public static function sealJson(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }

        return self::seal(is_string($v) ? $v : json_encode($v));
    }

    public static function openJson(mixed $v): mixed
    {
        if ($v === null || is_array($v)) {
            return $v;
        }
        $raw = self::open($v);

        return $raw === null || $raw === '' ? null : json_decode($raw, true);
    }

    /** Open the named columns of a raw row. */
    public static function openRow(array $row, array $cols): array
    {
        foreach ($cols as $c) {
            if (array_key_exists($c, $row)) {
                $row[$c] = self::open($row[$c]);
            }
        }

        return $row;
    }

    /** A Laravel encrypter payload: base64 JSON with iv, value and mac. */
    public static function isSealed(string $v): bool
    {
        if (strlen($v) < 60 || ! str_starts_with($v, 'eyJpdiI6')) {
            return false;
        }
        $p = json_decode((string) base64_decode($v, true), true);

        return is_array($p) && isset($p['iv'], $p['value'], $p['mac']);
    }
}
