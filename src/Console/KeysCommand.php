<?php

namespace Mcn\AgentSdk\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class KeysCommand extends Command
{
    protected $signature = 'mcn:keys {--path= : Path to save private key PEM} {--force : Overwrite existing private key}';

    protected $description = 'Generate an ES256 keypair for signing MCN host tokens';

    public function handle(): int
    {
        $path = $this->option('path') ?: storage_path('app/mcn/host_token_private.pem');

        if (File::exists($path) && !$this->option('force')) {
            $this->error("Key already exists at {$path}. Use --force to overwrite.");
            return self::FAILURE;
        }

        $key = $this->generateEcKey();
        if ($key === false) {
            $this->error('Failed to generate ES256 keypair via OpenSSL.');
            return self::FAILURE;
        }

        $privatePem = '';
        if (!openssl_pkey_export($key, $privatePem, null, $this->openSslOptions())) {
            $this->error('Failed to export ES256 private key.');
            return self::FAILURE;
        }

        $details = openssl_pkey_get_details($key);
        $publicPem = $details['key'] ?? '';

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $privatePem);
        @chmod($path, 0600);

        $this->info("Private key saved to: {$path}");
        $this->line('');
        $this->warn('Optional: you only need your own key if MCN must never hold your signing secret.');
        $this->line('Otherwise create MCN_APP_SECRET in MCN: Pengaturan App -> Login user.');
        $this->line('');
        $this->info('Set in .env (leave MCN_APP_SECRET empty, it takes precedence):');
        $this->line("MCN_PRIVATE_KEY={$path}");
        $this->line('MCN_KEY_ID=<key ID returned by MCN>');
        $this->line('');
        $this->info('Public key (register it through the MCN API with alg ES256):');
        $this->line($publicPem);

        return self::SUCCESS;
    }

    protected function generateEcKey(): mixed
    {
        $opts = $this->openSslOptions();
        return openssl_pkey_new($opts);
    }

    protected function openSslOptions(): array
    {
        $opts = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf',
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'openssl.cnf',
        ]);

        foreach ($candidates as $cnf) {
            if (is_file($cnf)) {
                $opts['config'] = $cnf;
                break;
            }
        }

        return $opts;
    }
}
