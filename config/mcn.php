<?php

$mcnRoutePrefix = trim((string) env('MCN_ROUTE_PREFIX', 'mcn'), '/');
$mcnAppUrl = rtrim(trim((string) env('APP_URL', '')), '/');
$mcnDefaultEndpointUrl = $mcnAppUrl !== ''
    ? $mcnAppUrl . ($mcnRoutePrefix !== '' ? '/' . $mcnRoutePrefix : '') . '/mcp'
    : '';
$mcnEndpointUrl = env('MCN_ENDPOINT_URL');

return [
    /*
    |--------------------------------------------------------------------------
    | MCN URL & JWKS
    |--------------------------------------------------------------------------
    */
    // URL dasar MCN (MCN_URL). Harus sama persis dengan MCN_SDK_ISSUER di server MCN.
    'issuer' => env('MCN_URL', ''),

    // URL JWKS publik MCN (default: {MCN_URL}/.well-known/mcn-sdk-jwks.json) atau path berkas lokal untuk pengujian.
    'jwks_uri' => env('MCN_JWKS_URI', null),

    // Endpoint MCP server tenant ini (MCN_ENDPOINT_URL, opsional). Default: {APP_URL}/{route_prefix}/mcp.
    'audience' => is_string($mcnEndpointUrl) && trim($mcnEndpointUrl) !== ''
        ? trim($mcnEndpointUrl)
        : $mcnDefaultEndpointUrl,

    /*
    |--------------------------------------------------------------------------
    | Host Token (Tenant -> MCN)
    |--------------------------------------------------------------------------
    */
    // Public ID aplikasi di MCN (MCN_APP_ID).
    'app_public_id' => env('MCN_APP_ID', ''),

    // Secret App dari MCN (MCN_APP_SECRET=<key ID>.<secret>) untuk menandatangani host token dengan HS256.
    'app_secret' => env('MCN_APP_SECRET', null),

    // Opsional, dipakai bila MCN_APP_SECRET kosong.
    // Kunci privat ES256 (MCN_PRIVATE_KEY: PEM string atau path ke berkas PEM) untuk menandatangani host token.
    'host_token_key' => env('MCN_PRIVATE_KEY', null),

    // Key ID (`kid`) pada header JWT host token (MCN_KEY_ID).
    'host_token_kid' => env('MCN_KEY_ID', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Autentikasi & Resolusi User Tenant
    |--------------------------------------------------------------------------
    */
    'guard' => env('MCN_GUARD', null),

    // Callable|string|null: menerima (string $sub, array $claims) dan mengembalikan Authenticatable|null.
    'user_resolver' => null,

    // Callable|string|null: menerima ($user) dan mengembalikan tier ('CONTACT'|'VERIFIED_STAFF').
    'tier_resolver' => null,

    /*
    |--------------------------------------------------------------------------
    | Cache, Batas Eksekusi, & Routing
    |--------------------------------------------------------------------------
    */
    // Store cache Laravel yang dipakai untuk JWKS, jti anti-replay, dan idempotency.
    'cache_store' => env('MCN_CACHE_STORE', null),

    // Batas waktu eksekusi handler tool (detik).
    'handler_timeout' => (int) env('MCN_HANDLER_TIMEOUT', 25),

    // Batas ukuran hasil serialisasi tools/call (byte). Default 100 KB.
    'max_result_bytes' => (int) env('MCN_MAX_RESULT_BYTES', 102400),

    // Prefix URL untuk endpoint MCP (/mcn/mcp) dan host token (/mcn/token).
    'route_prefix' => env('MCN_ROUTE_PREFIX', 'mcn'),

    // Direktori auto-discovery kelas McnTool.
    'tools_path' => null,
];
