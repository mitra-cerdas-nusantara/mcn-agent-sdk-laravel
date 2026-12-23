<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\RateLimiter;
use Mcn\AgentSdk\Auth\HostTokenSigner;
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

function hostTokenParts(string $token): array
{
    [$h, $p, $s] = explode('.', $token);

    return [
        json_decode(JwkConverter::base64UrlDecode($h), true),
        json_decode(JwkConverter::base64UrlDecode($p), true),
        "{$h}.{$p}",
        JwkConverter::base64UrlDecode($s),
    ];
}

test('signs HS256 with MCN_APP_SECRET, using the secret string bytes as the HMAC key', function () {
    // base64url text, so decoding it before the HMAC would change the signature
    $secret = 'c2VjcmV0LWJ5dGVzLWFzLWlz_-AAAA';
    config()->set('mcn.host_token_key', null);
    config()->set('mcn.app_secret', "k_abc.{$secret}");
    config()->set('mcn.tier_resolver', fn () => 'VERIFIED_STAFF');

    $token = $this->actingAs(new GenericUser(['id' => '99']))->getJson('/mcn/token')->assertOk()->json('token');
    [$header, $claims, $signingInput, $signature] = hostTokenParts($token);

    expect($header)->toBe(['alg' => 'HS256', 'typ' => 'JWT', 'kid' => 'k_abc']);
    expect(array_keys($claims))->toBe(['sub', 'aud', 'iat', 'exp', 'jti', 'tier']);
    expect($claims['sub'])->toBe('99');
    expect($claims['aud'])->toBe('app_pub_123');
    expect($claims['exp'] - $claims['iat'])->toBe(300);
    expect($claims['tier'])->toBe('VERIFIED_STAFF');
    expect(hash_equals(hash_hmac('sha256', $signingInput, $secret, true), $signature))->toBeTrue();
});

test('MCN_APP_SECRET wins over MCN_PRIVATE_KEY', function () {
    config()->set('mcn.app_secret', 'k_abc.topsecret');

    $token = app(HostTokenSigner::class)->sign(new GenericUser(['id' => '1']));
    [$header] = hostTokenParts($token);

    expect($header['alg'])->toBe('HS256');
    expect($header['kid'])->toBe('k_abc');
});

test('rejects a malformed MCN_APP_SECRET without echoing it', function (string $value) {
    config()->set('mcn.app_secret', $value);

    try {
        app(HostTokenSigner::class)->sign(new GenericUser(['id' => '1']));
        $this->fail('expected an exception');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('MCN_APP_SECRET')->toContain('<key ID>.<secret>');
        expect($e->getMessage())->not->toContain('Sup3rS3cret')->not->toContain('k_abc');
    }
})->with([
    'no dot' => 'Sup3rS3cret',
    'empty key ID' => '.Sup3rS3cret',
    'empty secret' => 'k_abc.',
    'extra dot' => 'k_abc.Sup3rS3cret.more',
]);
