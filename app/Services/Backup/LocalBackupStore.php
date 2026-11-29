<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class LocalBackupStore extends BackupStore
{
    public function __construct(private readonly string $root) {}

    private function p(string $key): string
    {
        if (str_contains($key, '..')) {
            throw new RuntimeException('Invalid backup key');
        }

        return rtrim($this->root, '/').'/'.ltrim($key, '/');
    }

    public function put(string $key, string $localPath): void
    {
        File::ensureDirectoryExists(dirname($this->p($key)), 0700);
        copy($localPath, $this->p($key));
    }

    public function putString(string $key, string $body): void
    {
        File::ensureDirectoryExists(dirname($this->p($key)), 0700);
        file_put_contents($this->p($key), $body);
    }

    public function get(string $key, string $localPath): void
    {
        if (! is_file($this->p($key))) {
            throw new RuntimeException("Backup object {$key} not found");
        }
        copy($this->p($key), $localPath);
    }

    public function getString(string $key): string
    {
        if (! is_file($this->p($key))) {
            throw new RuntimeException("Backup object {$key} not found");
        }

        return (string) file_get_contents($this->p($key));
    }

    public function exists(string $key): bool
    {
        return is_file($this->p($key));
    }

    public function keys(string $prefix): iterable
    {
        $base = $this->p($prefix);
        $root = rtrim($this->root, '/').'/';
        if (! is_dir($base)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $f) {
            yield substr((string) $f->getPathname(), strlen($root));
        }
    }

    public function describe(): string
    {
        return 'local:'.$this->root;
    }
}
