<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mcn\AgentSdk\Auth\JwksProvider;
use Mcn\AgentSdk\Auth\TokenVerificationException;
use Mcn\AgentSdk\Auth\TokenVerifier;

test('verifies all 23 conformance vectors in conformance/vectors.json', function () {
    $vectorsPath = realpath(__DIR__ . '/../../conformance/vectors.json');
    $keysPath = realpath(__DIR__ . '/../../conformance/keys.json');

    expect($vectorsPath)->not->toBeFalse();
    expect($keysPath)->not->toBeFalse();

    $data = json_decode(file_get_contents($vectorsPath), true);

    $jwks = new JwksProvider(Cache::store('array'), $keysPath);
    $verifier = new TokenVerifier(
        jwks: $jwks,
        cache: Cache::store('array'),
        issuer: $data['issuer'],
        audience: $data['audience'],
    );

    foreach ($data['vectors'] as $vector) {
        if ($vector['expect'] === 'ok') {
            $result = $verifier->verify($vector['token'], $vector['method'], (int) $vector['now']);
            expect($result['claims']['iss'])->toBe($data['issuer']);
        } else {
            $caught = null;
            try {
                $verifier->verify($vector['token'], $vector['method'], (int) $vector['now']);
            } catch (TokenVerificationException $e) {
                $caught = $e;
            }

            expect($caught)->toBeInstanceOf(TokenVerificationException::class, "Vector {$vector['name']} should fail");
            expect($caught->errorCode)->toBe($vector['expect'], "Vector {$vector['name']} expected {$vector['expect']}");
        }
    }
});

test('rejects replayed jti on second verification', function () {
    $vectorsPath = realpath(__DIR__ . '/../../conformance/vectors.json');
    $keysPath = realpath(__DIR__ . '/../../conformance/keys.json');
    $data = json_decode(file_get_contents($vectorsPath), true);
    $validUser = $data['vectors'][0];

    $cache = Cache::store('array');
    $verifier = new TokenVerifier(
        jwks: new JwksProvider($cache, $keysPath),
        cache: $cache,
        issuer: $data['issuer'],
        audience: $data['audience'],
    );

    $verifier->verify($validUser['token'], $validUser['method'], (int) $validUser['now'], true);

    expect(fn () => $verifier->verify($validUser['token'], $validUser['method'], (int) $validUser['now'], true))
        ->toThrow(TokenVerificationException::class, 'JWT jti replay detected');
});

test('jwks provider caches for 10m and falls back to 24h cache when unreachable', function () {
    $keysPath = realpath(__DIR__ . '/../../conformance/keys.json');
    $keysData = json_decode(file_get_contents($keysPath), true);

    Http::fakeSequence()
        ->push($keysData['jwks'], 200)
        ->push('', 500);

    $cache = Cache::store('array');
    $provider = new JwksProvider($cache, 'https://mcn.example.test/.well-known/mcn-sdk-jwks.json');

    $first = $provider->getKeys();
    expect($first)->toHaveCount(2);

    // Clear fresh cache to force refetch, which fails (500) and should fall back to 24h cache
    $reflection = new ReflectionMethod($provider, 'cacheKey');
    $freshKey = $reflection->invoke($provider, 'fresh');
    $cache->forget($freshKey);

    $fallback = $provider->getKeys();
    expect($fallback)->toHaveCount(2);
});

// Added by Bug investigation
test('allows service token for notifications/initialized method', function () {
    $vectorsPath = realpath(__DIR__ . '/../../conformance/vectors.json');
    $keysPath = realpath(__DIR__ . '/../../conformance/keys.json');
    $data = json_decode(file_get_contents($vectorsPath), true);
    $serviceVector = collect($data['vectors'])->firstWhere('name', 'valid-service-list');

    $cache = Cache::store('array');
    $verifier = new TokenVerifier(
        jwks: new JwksProvider($cache, $keysPath),
        cache: $cache,
        issuer: $data['issuer'],
        audience: $data['audience'],
    );

    $result = $verifier->verify($serviceVector['token'], 'notifications/initialized', (int) $serviceVector['now']);
    expect($result['kind'])->toBe('service');
});

function verifyMinted(array $header, array $claims, string $method = 'tools/call'): array
{
    $keysPath = realpath(__DIR__ . '/../../conformance/keys.json');
    $cache = Cache::store('array');
    $verifier = new TokenVerifier(
        jwks: new JwksProvider($cache, $keysPath),
        cache: $cache,
        issuer: 'https://mcn.example.test',
        audience: 'https://tenant.example.test/mcn/mcp',
    );
    $minter = new class {
        use \Mcn\AgentSdk\Tests\Concerns\MintsTestTokens {
            createTestKeyPair as public;
            mintTestJwt as public;
        }
    };

    return $verifier->verify(
        $minter->mintTestJwt($minter->createTestKeyPair()['privatePem'], $header, $claims),
        $method,
    );
}

test('accepts a bot token for every method', function (string $method) {
    $result = verifyMinted(['typ' => 'mcn-bot+jwt'], ['sub' => 'mcn:bot:b1'], $method);

    expect($result['kind'])->toBe('bot');
})->with(['tools/call', 'tools/list', 'initialize', 'notifications/initialized']);

test('rejects an invalid bot token or a user token posing as a bot', function (string $typ, array $claims) {
    $caught = null;
    try {
        verifyMinted(['typ' => $typ], $claims);
    } catch (TokenVerificationException $e) {
        $caught = $e;
    }

    expect($caught?->errorCode)->toBe('unauthorized');
})->with([
    'bot with another scope' => ['mcn-bot+jwt', ['sub' => 'mcn:bot:b1', 'scope' => 'tools:list']],
    'bot with empty sub' => ['mcn-bot+jwt', ['sub' => '']],
    'bot with a user sub' => ['mcn-bot+jwt', ['sub' => 'user-1']],
    'bot with only the prefix' => ['mcn-bot+jwt', ['sub' => 'mcn:bot:']],
    'user token with the bot prefix' => ['mcn-user+jwt', ['sub' => 'mcn:bot:b1']],
]);

test('accepts a guest token for every method', function (string $method) {
    $result = verifyMinted(['typ' => 'mcn-guest+jwt'], ['sub' => 'mcn:guest:s1'], $method);

    expect($result['kind'])->toBe('guest');
})->with(['initialize', 'tools/list', 'tools/call']);

test('rejects an invalid guest token or a user token using the guest prefix', function (string $typ, array $claims) {
    expect(fn () => verifyMinted(['typ' => $typ], $claims, 'tools/call'))
        ->toThrow(TokenVerificationException::class);
})->with([
    'guest with another scope' => ['mcn-guest+jwt', ['sub' => 'mcn:guest:s1', 'scope' => 'tools:list']],
    'guest without the prefix' => ['mcn-guest+jwt', ['sub' => 's1']],
    'guest with only the prefix' => ['mcn-guest+jwt', ['sub' => 'mcn:guest:']],
    'user token with the guest prefix' => ['mcn-user+jwt', ['sub' => 'mcn:guest:s1']],
]);
