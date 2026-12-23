<?php

use Illuminate\Support\Facades\Route;

test('service provider registers mcn config keys and routes', function () {
    $config = config('mcn');

    expect($config)->toHaveKeys([
        'issuer',
        'jwks_uri',
        'audience',
        'app_public_id',
        'host_token_key',
        'host_token_kid',
        'guard',
        'user_resolver',
        'tier_resolver',
        'cache_store',
        'handler_timeout',
        'max_result_bytes',
        'route_prefix',
    ]);

    expect($config['handler_timeout'])->toBe(25);
    expect($config['max_result_bytes'])->toBe(102400);
    expect($config['route_prefix'])->toBe('mcn');

    expect(Route::has('mcn.mcp'))->toBeTrue();
    expect(Route::has('mcn.token'))->toBeTrue();
});

function loadMcnConfigWithEnv(array $env): array
{
    $keys = [
        'APP_URL',
        'MCN_URL',
        'MCN_ENDPOINT_URL',
        'MCN_APP_ID',
        'MCN_PRIVATE_KEY',
        'MCN_KEY_ID',
        'MCN_ROUTE_PREFIX',
        'MCN_ISSUER',
        'MCN_AUDIENCE',
        'MCN_APP_PUBLIC_ID',
        'MCN_HOST_TOKEN_KEY',
        'MCN_HOST_TOKEN_KID',
    ];

    $backup = [];
    foreach ($keys as $key) {
        $backup[$key] = [
            'getenv' => getenv($key),
            'env' => $_ENV[$key] ?? null,
            'hasEnv' => array_key_exists($key, $_ENV),
            'server' => $_SERVER[$key] ?? null,
            'hasServer' => array_key_exists($key, $_SERVER),
        ];

        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }

    foreach ($env as $key => $value) {
        if ($value === null) {
            continue;
        }
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    try {
        return require __DIR__ . '/../../config/mcn.php';
    } finally {
        foreach ($keys as $key) {
            $prev = $backup[$key];
            if ($prev['getenv'] === false) {
                putenv($key);
            } else {
                putenv("{$key}={$prev['getenv']}");
            }
            if ($prev['hasEnv']) {
                $_ENV[$key] = $prev['env'];
            } else {
                unset($_ENV[$key]);
            }
            if ($prev['hasServer']) {
                $_SERVER[$key] = $prev['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
    }
}

test('config derives default MCN_ENDPOINT_URL from APP_URL and MCN_ROUTE_PREFIX', function () {
    $withAppUrl = loadMcnConfigWithEnv([
        'APP_URL' => 'https://tenant.example.com/',
    ]);
    expect($withAppUrl['audience'])->toBe('https://tenant.example.com/mcn/mcp');

    $withCustomPrefix = loadMcnConfigWithEnv([
        'APP_URL' => 'https://tenant.example.com/',
        'MCN_ROUTE_PREFIX' => '/custom-mcn/',
    ]);
    expect($withCustomPrefix['audience'])->toBe('https://tenant.example.com/custom-mcn/mcp');

    $withoutAppUrl = loadMcnConfigWithEnv([
        'APP_URL' => '',
    ]);
    expect($withoutAppUrl['audience'])->toBe('');

    $explicitEndpoint = loadMcnConfigWithEnv([
        'APP_URL' => 'https://tenant.example.com',
        'MCN_ENDPOINT_URL' => 'https://override.example.com/api/mcp',
    ]);
    expect($explicitEndpoint['audience'])->toBe('https://override.example.com/api/mcp');
});

test('config ignores legacy env names', function () {
    $config = loadMcnConfigWithEnv([
        'MCN_ISSUER' => 'https://old-issuer.example.com',
        'MCN_AUDIENCE' => 'https://old-audience.example.com/mcn/mcp',
        'MCN_APP_PUBLIC_ID' => 'old_app_id',
        'MCN_HOST_TOKEN_KEY' => 'old-key',
        'MCN_HOST_TOKEN_KID' => 'old-kid',
    ]);

    expect($config['issuer'])->toBe('');
    expect($config['audience'])->toBe('');
    expect($config['app_public_id'])->toBe('');
    expect($config['host_token_key'])->toBeNull();
    expect($config['host_token_kid'])->toBe('default');
});
