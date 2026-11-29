<?php

namespace App\Services\Backup;

use RuntimeException;

/** Where snapshots live: S3 (production) or a local directory (development and tests). Keys are relative to the prefix. */
abstract class BackupStore
{
    abstract public function put(string $key, string $localPath): void;

    abstract public function putString(string $key, string $body): void;

    abstract public function get(string $key, string $localPath): void;

    abstract public function getString(string $key): string;

    abstract public function exists(string $key): bool;

    /** Every key under the prefix (recursive). @return iterable<string> */
    abstract public function keys(string $prefix): iterable;

    abstract public function describe(): string;

    public static function make(): self
    {
        $c = config('legacy.backup');
        if (($c['driver'] ?? 's3') === 'local') {
            return new LocalBackupStore((string) $c['local_path']);
        }
        if (empty($c['bucket'])) {
            throw new RuntimeException('BACKUP_S3_BUCKET is not set.');
        }

        return new S3BackupStore((string) $c['bucket'], (string) $c['prefix'], (string) config('legacy.kms.region'), $c['kms_key_id'] ?: null);
    }
}
