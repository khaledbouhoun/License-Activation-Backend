<?php

namespace App\Console\Commands;

use App\Services\LicenseSigner;
use Illuminate\Console\Command;

/**
 * Creates the Ed25519 key used to sign activation/check responses and
 * writes it into .env as LICENSE_SIGNING_KEY. Only the public key is printed.
 */
class GenerateSigningKey extends Command
{
    protected $signature = 'licensing:signing-key {--force : Replace an existing key}';

    protected $description = 'Generate the Ed25519 key that signs licence responses';

    public function handle(): int
    {
        $envPath = $this->laravel->environmentFilePath();

        if (! is_file($envPath) || ! is_writable($envPath)) {
            $this->error('.env not found or not writable.');

            return self::FAILURE;
        }

        $contents = file_get_contents($envPath);
        $hasKey = (bool) preg_match('/^LICENSE_SIGNING_KEY=.+$/m', $contents);

        if ($hasKey && ! $this->option('force')) {
            $this->error('LICENSE_SIGNING_KEY is already set. Use --force to replace it (clients pinned to the old public key will reject new signatures).');

            return self::FAILURE;
        }

        $secret = base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        $line = 'LICENSE_SIGNING_KEY='.$secret;

        $contents = preg_match('/^LICENSE_SIGNING_KEY=.*$/m', $contents)
            ? preg_replace('/^LICENSE_SIGNING_KEY=.*$/m', $line, $contents)
            : rtrim($contents, "\r\n").PHP_EOL.PHP_EOL.'# Ed25519 key that signs licence responses'.PHP_EOL.$line.PHP_EOL;

        file_put_contents($envPath, $contents);

        $signer = new LicenseSigner(base64_decode($secret));
        $this->info('Signing key written to .env (secret not shown).');
        $this->line('Public key: '.$signer->publicKey());
        $this->line('Key id:     '.$signer->keyId());
        $this->line('Run `php artisan config:cache` if the configuration is cached.');

        return self::SUCCESS;
    }
}
