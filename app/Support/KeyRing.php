<?php

namespace App\Support;

use App\Support\Kms\AwsKms;
use App\Support\Kms\Kms;
use App\Support\Kms\LocalKms;
use RuntimeException;

/**
 * Application keys held by KMS. KMS_SECRETS is a KMS-encrypted JSON keyring (APP_KEY, vault root key and their
 * predecessors); nothing on disk can open it without the instance role. Unwrapped keys are cached for an hour in
 * memory-backed /run (0700 dir, 0600 file, owner-checked) so requests don't each call KMS; a reboot clears them.
 */
final class KeyRing
{
    public const CONTEXT = ['app' => 'mcnutt-legacy', 'purpose' => 'keyring'];

    private static ?string $mode = null;

    private static ?Kms $kms = null;

    public static function kms(): Kms
    {
        return self::$kms ??= config('legacy.kms.driver') === 'local' ? LocalKms::make() : AwsKms::make();
    }

    /** Test seam. */
    public static function useKms(?Kms $kms): void
    {
        self::$kms = $kms;
    }

    /** 'kms' when keys came from the KMS keyring, 'env' when they are plain environment values. */
    public static function mode(): string
    {
        return self::$mode ?? 'env';
    }

    /** Called first in AppServiceProvider::register(), before anything resolves the encrypter or the vault. */
    public static function boot(): void
    {
        $blob = (string) config('legacy.kms.secrets');
        if ($blob === '') {
            self::$mode = 'env';

            return;
        }
        // config:cache serializes the booted config; unwrapped keys must never reach bootstrap/cache on disk.
        if (app()->runningInConsole() && array_intersect(array_slice((array) ($_SERVER['argv'] ?? []), 1, 1), ['config:cache', 'optimize', 'config:show', 'about'])) {
            self::$mode = 'kms';

            return;
        }
        $keys = self::fromCache($blob) ?? self::unwrap($blob);
        self::apply($keys);
        self::$mode = 'kms';
    }

    public static function apply(array $keys): void
    {
        if (empty($keys['app_key']) || empty($keys['vault_root_key'])) {
            throw new RuntimeException('KMS keyring is incomplete.');
        }
        config([
            'app.key' => $keys['app_key'],
            'app.previous_keys' => array_values(array_filter((array) ($keys['app_previous_keys'] ?? []))),
            'legacy.vault.root_key' => $keys['vault_root_key'],
            'legacy.vault.root_key_id' => $keys['vault_root_key_id'] ?? config('legacy.vault.root_key_id'),
            'legacy.vault.previous_keys' => (string) ($keys['vault_previous_keys'] ?? ''),
        ]);
    }

    /** The keyring as it would be sealed: the keys currently in effect. */
    public static function current(): array
    {
        return array_filter([
            'app_key' => (string) config('app.key'),
            'app_previous_keys' => array_values(array_filter((array) config('app.previous_keys', []))),
            'vault_root_key' => (string) config('legacy.vault.root_key'),
            'vault_root_key_id' => (string) config('legacy.vault.root_key_id'),
            'vault_previous_keys' => (string) config('legacy.vault.previous_keys'),
            'sealed_at' => now()->toIso8601String(),
        ], fn ($v) => $v !== '' && $v !== []);
    }

    public static function seal(array $keys): string
    {
        return self::kms()->encrypt(json_encode($keys), self::CONTEXT);
    }

    public static function unwrap(string $blob): array
    {
        try {
            $keys = json_decode(self::kms()->decrypt($blob, self::CONTEXT), true);
        } catch (\Throwable $e) {
            throw new RuntimeException('Cannot unwrap the KMS keyring: '.$e->getMessage(), 0, $e);
        }
        if (! is_array($keys)) {
            throw new RuntimeException('KMS keyring is not valid JSON.');
        }
        self::toCache($blob, $keys);

        return $keys;
    }

    private static function fromCache(string $blob): ?array
    {
        $path = (string) config('legacy.kms.cache_path');
        if ($path === '' || ! self::safeDir(dirname($path)) || ! is_file($path) || fileowner($path) !== posix_geteuid()) {
            return null;
        }
        $c = json_decode((string) @file_get_contents($path), true);
        if (! is_array($c) || ($c['h'] ?? '') !== hash('sha256', $blob) || ($c['exp'] ?? 0) < time() || ! is_array($c['keys'] ?? null)) {
            return null;
        }

        return $c['keys'];
    }

    private static function toCache(string $blob, array $keys): void
    {
        $path = (string) config('legacy.kms.cache_path');
        if ($path === '' || ! function_exists('posix_geteuid')) {
            return;
        }
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (! self::safeDir($dir)) {
            return;
        }
        $tmp = $dir.'/.keyring.'.bin2hex(random_bytes(6));
        $old = umask(0077);
        try {
            if (@file_put_contents($tmp, json_encode(['h' => hash('sha256', $blob), 'exp' => time() + (int) config('legacy.kms.cache_ttl', 3600), 'keys' => $keys])) !== false) {
                @rename($tmp, $path);
            }
        } finally {
            umask($old);
            @unlink($tmp);
        }
    }

    /** Only a directory owned by this process's user and closed to everyone else holds unwrapped keys. */
    private static function safeDir(string $dir): bool
    {
        return function_exists('posix_geteuid') && is_dir($dir) && ! is_link($dir) && fileowner($dir) === posix_geteuid() && (fileperms($dir) & 0077) === 0;
    }

    public static function forgetCache(): void
    {
        $path = (string) config('legacy.kms.cache_path');
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
    }
}
