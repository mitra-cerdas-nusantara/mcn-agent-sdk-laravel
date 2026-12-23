<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $body = [
        'app' => 'mcn-agent-sdk-workbench',
        'mcp' => url('/mcn/mcp'),
        'token' => url('/mcn/token'),
    ];

    // Lets the developer see what the HTTP server really uses; no secrets here.
    if (config('app.debug')) {
        $issuer = (string) config('mcn.issuer');
        $body['config'] = [
            'issuer' => $issuer,
            'audience' => config('mcn.audience'),
            'jwks_uri' => config('mcn.jwks_uri') ?: rtrim($issuer, '/') . '/.well-known/mcn-sdk-jwks.json',
            'database' => config('database.default'),
        ];
    }

    return response()->json($body);
});
