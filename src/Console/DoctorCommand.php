<?php

namespace Mcn\AgentSdk\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Mcn\AgentSdk\Auth\HostTokenSigner;
use Mcn\AgentSdk\Tools\ToolRegistry;

class DoctorCommand extends Command
{
    protected $signature = 'mcn:doctor';

    protected $description = 'Diagnose MCN Agent SDK configuration, JWKS reachability, cache store, keys, and tools';

    public function handle(ToolRegistry $registry): int
    {
        $hasFailure = false;

        // 1. Config check
        $issuer = (string) config('mcn.issuer', '');
        $audience = (string) config('mcn.audience', '');
        $appPublicId = (string) config('mcn.app_public_id', '');

        if ($issuer === '') {
            $this->error('[FAIL] MCN_URL (mcn.issuer) must be configured.');
            $hasFailure = true;
        }

        if ($audience === '') {
            $this->error('[FAIL] MCN_ENDPOINT_URL (mcn.audience) is empty. Set APP_URL or MCN_ENDPOINT_URL.');
            $hasFailure = true;
        }

        if ($issuer !== '' && $audience !== '') {
            $this->info("[OK] Config MCN_URL={$issuer}, MCN_ENDPOINT_URL={$audience}");
        }

        if ($appPublicId === '') {
            $this->warn('[WARN] MCN_APP_ID (mcn.app_public_id) is empty (required for /mcn/token).');
        }

        // 2. JWKS reachability & clock skew
        $jwksUri = (string) (config('mcn.jwks_uri') ?: rtrim($issuer, '/') . '/.well-known/mcn-sdk-jwks.json');
        if ($jwksUri === '' || $jwksUri === '/.well-known/mcn-sdk-jwks.json') {
            $this->error('[FAIL] JWKS URI cannot be determined.');
            $hasFailure = true;
        } elseif (!preg_match('/^https?:\/\//i', $jwksUri)) {
            if (is_file($jwksUri)) {
                $this->info("[OK] Local JWKS file found: {$jwksUri}");
            } else {
                $this->error("[FAIL] Local JWKS file not found: {$jwksUri}");
                $hasFailure = true;
            }
        } else {
            try {
                $resp = Http::timeout(5)->get($jwksUri);
                if ($resp->successful() && is_array($resp->json('keys') ?? $resp->json('jwks.keys'))) {
                    $this->info("[OK] JWKS reachable: {$jwksUri}");
                    $dateHeader = $resp->header('Date');
                    if ($dateHeader) {
                        $remoteTs = strtotime($dateHeader);
                        if ($remoteTs !== false) {
                            $skew = abs(time() - $remoteTs);
                            if ($skew > 20) {
                                $this->warn("[WARN] Clock skew with issuer is {$skew}s (leeway is 30s).");
                            } else {
                                $this->info("[OK] Clock skew: {$skew}s");
                            }
                        }
                    }
                } else {
                    $this->error("[FAIL] JWKS endpoint returned HTTP {$resp->status()}");
                    $hasFailure = true;
                }
            } catch (\Throwable $e) {
                $this->error("[FAIL] JWKS unreachable: {$e->getMessage()}");
                $hasFailure = true;
            }
        }

        // 3. Shared cache store check
        $storeName = config('mcn.cache_store') ?: config('cache.default');
        $driver = config("cache.stores.{$storeName}.driver");
        if (in_array($driver, ['array', 'file', 'null'], true)) {
            $this->warn("[WARN] Cache store '{$storeName}' uses '{$driver}' driver; use redis/database/memcached for shared jti & idempotency across workers.");
        } else {
            $this->info("[OK] Shared cache store '{$storeName}' ({$driver}).");
        }

        // 4. Host token key validity
        $appSecret = (string) config('mcn.app_secret', '');
        $keyConfig = (string) config('mcn.host_token_key', '');
        if ($appSecret !== '') {
            if (HostTokenSigner::parseAppSecret($appSecret) !== null) {
                $this->info('[OK] MCN_APP_SECRET is well formed.');
            } else {
                $this->error('[FAIL] ' . HostTokenSigner::APP_SECRET_FORMAT_ERROR . '.');
                $hasFailure = true;
            }
        } elseif ($keyConfig === '') {
            $this->warn('[WARN] MCN_APP_SECRET is not configured. Create one in MCN: Pengaturan App -> Login user.');
        } else {
            $pem = (!str_contains($keyConfig, 'BEGIN ') && is_file($keyConfig))
                ? (string) file_get_contents($keyConfig)
                : str_replace('\n', "\n", $keyConfig);

            if (openssl_pkey_get_private($pem) !== false) {
                $this->info('[OK] Host token private key is valid.');
            } else {
                $this->error('[FAIL] MCN_PRIVATE_KEY (mcn.host_token_key) is not a valid private key.');
                $hasFailure = true;
            }
        }

        // 5. Tool validation
        $toolErrors = $registry->validationErrors();
        if ($toolErrors !== []) {
            $hasFailure = true;
            foreach ($toolErrors as $err) {
                $this->error("[FAIL] Tool validation: {$err}");
            }
        } else {
            $count = count($registry->all());
            $this->info("[OK] {$count} tool(s) validated.");
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}
