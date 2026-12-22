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
