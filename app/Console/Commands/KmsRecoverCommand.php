<?php

namespace App\Console\Commands;

use App\Support\KeyRing;
use Illuminate\Console\Command;
use RuntimeException;

/** Disaster recovery: open an offline key escrow and seal its keys under the current KMS key (e.g. a new account or region). */
class KmsRecoverCommand extends Command
{
    protected $signature = 'legacy:kms-recover {escrow : Path to the escrow file written by legacy:kms-seal --escrow}';

    protected $description = 'Restore the application keys from an offline escrow file into a new KMS keyring';

    public function handle(): int
    {
        $env = app()->environmentFilePath();
        if (! is_writable($env)) {
            $this->error("{$env} is not writable; run this as root (sudo).");

            return self::FAILURE;
        }
        $doc = json_decode((string) file_get_contents((string) $this->argument('escrow')), true);
        if (($doc['format'] ?? '') !== 'mcnutt-legacy-key-escrow/1') {
            $this->error('Not a McNutt Legacy key escrow file.');

            return self::FAILURE;
        }
        $pass = (string) $this->secret('Escrow passphrase');
        $k = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pass, base64_decode($doc['salt']), (int) $doc['ops'], (int) $doc['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $plain = sodium_crypto_secretbox_open(base64_decode($doc['ciphertext']), base64_decode($doc['nonce']), $k);
        sodium_memzero($k);
        $keys = $plain === false ? null : json_decode($plain, true);
        if (! is_array($keys) || empty($keys['app_key']) || empty($keys['vault_root_key'])) {
            throw new RuntimeException('Wrong passphrase or damaged escrow file.');
        }
        KmsSealCommand::rewriteEnv($env, ['KMS_SECRETS' => KeyRing::seal($keys), 'APP_KEY' => '', 'VAULT_ROOT_KEY' => '', 'VAULT_PREVIOUS_KEYS' => '']);
        KeyRing::forgetCache();
        $this->info('Keys from the escrow are now sealed with '.KeyRing::kms()->describe().'. Rebuild the config cache and reload PHP-FPM.');

        return self::SUCCESS;
    }
}
