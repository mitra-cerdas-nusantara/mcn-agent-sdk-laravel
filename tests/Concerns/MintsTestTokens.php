<?php

namespace Mcn\AgentSdk\Tests\Concerns;

use Illuminate\Support\Str;
use Mcn\AgentSdk\Auth\JwkConverter;

trait MintsTestTokens
{
    protected function createTestKeyPair(string $kid = 'test-1'): array
    {
        $keysPath = realpath(__DIR__ . '/../../../conformance/keys.json');
        $data = json_decode(file_get_contents($keysPath), true);
        $privJwk = $data['privateKeys'][$kid] ?? $data['privateKeys']['test-1'];

        return [
            'kid' => $privJwk['kid'],
            'privatePem' => JwkConverter::ecPrivateJwkToPem($privJwk),
            'jwks' => $data['jwks'],
            'jwksPath' => $keysPath,
        ];
    }

    protected function mintTestJwt(string $privatePem, array $headerOverrides = [], array $payloadOverrides = []): string
    {
        $now = time();
        $header = array_merge([
            'alg' => 'ES256',
            'kid' => 'test-1',
            'typ' => 'mcn-user+jwt',
        ], $headerOverrides);

        $isService = ($header['typ'] ?? '') === 'mcn-service+jwt';
        $payload = array_merge(array_filter([
            'iss' => 'https://mcn.example.test',
            'aud' => 'https://tenant.example.test/mcn/mcp',
            'sub' => $isService ? null : 'user-1',
            'tid' => 'tenant-1',
            'scope' => $isService ? 'tools:list' : 'tools:call',
            'iat' => $now - 5,
            'exp' => $now + 55,
            'jti' => (string) Str::uuid(),
            'rid' => (string) Str::uuid(),
        ], fn ($v) => $v !== null), $payloadOverrides);

        $encodedHeader = JwkConverter::base64UrlEncode(json_encode($header));
        $encodedPayload = JwkConverter::base64UrlEncode(json_encode($payload));
        $signingInput = $encodedHeader . '.' . $encodedPayload;

        openssl_sign($signingInput, $derSig, $privatePem, OPENSSL_ALGO_SHA256);
        $p1363 = JwkConverter::derToP1363($derSig);

        return $signingInput . '.' . JwkConverter::base64UrlEncode($p1363);
    }
}
