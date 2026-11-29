<?php

namespace App\Console\Commands;

use App\Support\KeyRing;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Move APP_KEY and the vault root key into a KMS-encrypted keyring (KMS_SECRETS) and blank them in the env file.
 * Run as root on the server (the env file is root-owned): sudo /usr/local/sbin/mcnutt-legacy-kms-seal
 */
class KmsSealCommand extends Command
{
    protected $signature = 'legacy:kms-seal
        {--escrow= : Also write a passphrase-protected offline escrow copy of the keys to this path}
        {--rewrap : Re-encrypt an existing keyring under the current KMS_KEY_ID (e.g. after moving to a new key)}';

    protected $description = 'Seal the application keys with AWS KMS and remove them from the environment file';

    public function handle(): int
    {
        $env = app()->environmentFilePath();
        if (! is_writable($env)) {
            $this->error("{$env} is not writable; run this as root (sudo).");

            return self::FAILURE;
        }
        if (! config('legacy.kms.key_id') && config('legacy.kms.driver') !== 'local') {
            $this->error('Set KMS_KEY_ID (and AWS_DEFAULT_REGION) in the env file first.');

            return self::FAILURE;
        }
        $sealed = (string) config('legacy.kms.secrets') !== '';
        if ($sealed && ! $this->option('rewrap')) {
            $this->info('Keys are already sealed with KMS (KMS_SECRETS is set). Use --rewrap to move them to another key.');

            return self::SUCCESS;
        }
        $keys = KeyRing::current();
        if (strlen((string) base64_decode((string) ($keys['vault_root_key'] ?? ''), true)) !== 32 || ! str_starts_with((string) ($keys['app_key'] ?? ''), 'base64:')) {
            $this->error('APP_KEY or VAULT_ROOT_KEY is missing or malformed; nothing was changed.');

            return self::FAILURE;
        }

        $blob = KeyRing::seal($keys);
        $round = json_decode(KeyRing::kms()->decrypt($blob, KeyRing::CONTEXT), true);
        if (($round['app_key'] ?? null) !== $keys['app_key'] || ($round['vault_root_key'] ?? null) !== $keys['vault_root_key']) {
            throw new RuntimeException('KMS round trip did not return the same keys; nothing was changed.');
        }
        if ($path = $this->option('escrow')) {
            $this->writeEscrow((string) $path, $keys);
        }
        $this->rewriteEnv($env, ['KMS_SECRETS' => $blob, 'APP_KEY' => '', 'VAULT_ROOT_KEY' => '', 'VAULT_PREVIOUS_KEYS' => '']);
        KeyRing::forgetCache();
        $this->info('Sealed with '.KeyRing::kms()->describe().'. APP_KEY and VAULT_ROOT_KEY are no longer in '.$env.'.');
        $this->line('Next: rebuild the config cache as the app user and reload PHP-FPM (the mcnutt-legacy-kms-seal script does both).');

        return self::SUCCESS;
    }

    private function writeEscrow(string $path, array $keys): void
    {
        $pass = (string) $this->secret('Escrow passphrase (at least 16 characters; store it apart from the file)');
        if (strlen($pass) < 16 || $pass !== (string) $this->secret('Repeat the passphrase')) {
            throw new RuntimeException('Passphrases were too short or did not match; nothing was changed.');
        }
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE;
        $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE;
        $k = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pass, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $doc = ['format' => 'mcnutt-legacy-key-escrow/1', 'created_at' => now()->toIso8601String(), 'kdf' => 'argon2id', 'ops' => $ops, 'mem' => $mem,
            'salt' => base64_encode($salt), 'nonce' => base64_encode($nonce), 'ciphertext' => base64_encode(sodium_crypto_secretbox(json_encode($keys), $nonce, $k))];
        sodium_memzero($k);
        $old = umask(0077);
        file_put_contents($path, json_encode($doc, JSON_PRETTY_PRINT));
        umask($old);
        $this->info("Escrow written to {$path}. Move it offline and delete it from the server.");
    }

    /** Replace or append KEY=value lines, keeping the file's owner, group and mode; written atomically. */
    public static function rewriteEnv(string $path, array $values): void
    {
        $real = realpath($path) ?: $path;
        $lines = file($real, FILE_IGNORE_NEW_LINES);
        foreach ($values as $k => $v) {
            $found = false;
            foreach ($lines as $i => $line) {
                if (preg_match('/^\s*'.preg_quote($k, '/').'\s*=/', $line)) {
                    $lines[$i] = "{$k}={$v}";
                    $found = true;
                }
            }
            if (! $found) {
                $lines[] = "{$k}={$v}";
            }
        }
        $tmp = dirname($real).'/.'.basename($real).'.'.bin2hex(random_bytes(4));
        $old = umask(0077);
        file_put_contents($tmp, implode("\n", $lines)."\n");
        umask($old);
        @chown($tmp, fileowner($real));
        @chgrp($tmp, filegroup($real));
        chmod($tmp, fileperms($real) & 0777);
        rename($tmp, $real);
    }
}
