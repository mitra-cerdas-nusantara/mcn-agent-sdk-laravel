<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\RateLimiter;
use Mcn\AgentSdk\Auth\JwkConverter;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;

uses(MintsTestTokens::class);

beforeEach(function () {
    $keys = $this->createTestKeyPair('host-kid-1');
    $this->jwks = $keys['jwks'];

    config()->set('mcn.app_public_id', 'app_pub_123');
    config()->set('mcn.host_token_key', $keys['privatePem']);
    config()->set('mcn.host_token_kid', 'host-kid-1');
});

test('returns 401 when unauthenticated', function () {
    $resp = $this->getJson('/mcn/token');
    $resp->assertStatus(401);
});

test('issues ES256 host token with exact claims, 300s ttl, no-store header, and no role or email', function () {
    $user = new GenericUser([
        'id' => '99',
        'email' => 'secret@example.test',
        'role' => 'admin',
    ]);

    config()->set('mcn.tier_resolver', fn ($u) => 'VERIFIED_STAFF');

    $resp = $this->actingAs($user)->getJson('/mcn/token');

    $resp->assertStatus(200)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonStructure(['token', 'expires_in'])
        ->assertJson(['expires_in' => 300]);

    $token = $resp->json('token');
    [$h, $p, $s] = explode('.', $token);
    $header = json_decode(JwkConverter::base64UrlDecode($h), true);
    $claims = json_decode(JwkConverter::base64UrlDecode($p), true);

    expect($header['alg'])->toBe('ES256');
    expect($header['kid'])->toBe('host-kid-1');

    expect($claims['sub'])->toBe('99');
    expect($claims['aud'])->toBe('app_pub_123');
    expect($claims['exp'] - $claims['iat'])->toBe(300);
    expect($claims['tier'])->toBe('VERIFIED_STAFF');
    expect($claims['jti'])->not->toBeEmpty();
    expect($claims)->not->toHaveKey('role');
    expect($claims)->not->toHaveKey('email');

    // Verify signature against public JWK
    $pem = JwkConverter::ecJwkToPem($this->jwks['keys'][0]);
    $der = JwkConverter::p1363ToDer(JwkConverter::base64UrlDecode($s));
    expect(openssl_verify("{$h}.{$p}", $der, $pem, OPENSSL_ALGO_SHA256))->toBe(1);
});

test('rate limits host token endpoint at 30 requests per minute per user', function () {
    $user = new GenericUser(['id' => 'rate-user-1']);
    RateLimiter::clear('mcn:host-token:rate-user-1');

    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($user)->getJson('/mcn/token')->assertStatus(200);
    }

    $this->actingAs($user)->getJson('/mcn/token')->assertStatus(429);
});
