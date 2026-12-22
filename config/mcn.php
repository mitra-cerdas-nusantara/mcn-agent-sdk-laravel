<?php

return [
    /*
    |--------------------------------------------------------------------------
    | MCN Issuer & JWKS
    |--------------------------------------------------------------------------
    */
    'issuer' => env('MCN_ISSUER', ''),

    // URL JWKS publik MCN (default: {issuer}/.well-known/mcn-sdk-jwks.json) atau path berkas lokal untuk pengujian.
    'jwks_uri' => env('MCN_JWKS_URI', null),

    // Identitas server tenant ini (cocok dengan klaim `aud` JWT dari MCN).
    'audience' => env('MCN_AUDIENCE', ''),

    /*
    |--------------------------------------------------------------------------
    | Host Token (Tenant -> MCN)
    |--------------------------------------------------------------------------
    */
    'app_public_id' => env('MCN_APP_PUBLIC_ID', ''),

    // Kunci privat ES256 (PEM string atau path ke berkas PEM) untuk menandatangani host token.
    'host_token_key' => env('MCN_HOST_TOKEN_KEY', null),

    // Key ID (`kid`) pada header JWT host token.
    'host_token_kid' => env('MCN_HOST_TOKEN_KID', 'default'),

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
