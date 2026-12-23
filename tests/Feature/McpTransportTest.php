<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mcn\AgentSdk\Facades\Mcn;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;

uses(MintsTestTokens::class);

beforeEach(function () {
    Mcn::clear();
    $keys = $this->createTestKeyPair();
    $this->privatePem = $keys['privatePem'];

    config()->set('mcn.issuer', 'https://mcn.example.test');
    config()->set('mcn.audience', 'https://tenant.example.test/mcn/mcp');
    config()->set('mcn.jwks_uri', $keys['jwksPath']);
    config()->set('mcn.user_resolver', fn (string $sub) => new GenericUser(['id' => $sub]));
});

test('handles initialize and rejects unsupported protocol version', function () {
    $jwt = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);

    $ok = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '1',
        'method' => 'initialize',
        'params' => ['protocolVersion' => '1'],
    ], [
        'Authorization' => "Bearer {$jwt}",
        'MCN-Protocol-Version' => '1',
    ]);

    $ok->assertStatus(200)->assertJsonPath('result.protocolVersion', '1');

    $jwt2 = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);
    $bad = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '2',
        'method' => 'initialize',
        'params' => ['protocolVersion' => '999'],
    ], [
        'Authorization' => "Bearer {$jwt2}",
        'MCN-Protocol-Version' => '999',
    ]);

    $bad->assertStatus(400)->assertJsonPath('error.data.code', 'unsupported_protocol_version');
});

// Added by Bug investigation
test('accepts supported dated MCP protocol versions and echoes requested version', function (string $version) {
    $jwt = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);

    $resp = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => 'mcp-ver-1',
        'method' => 'initialize',
        'params' => ['protocolVersion' => $version],
    ], [
        'Authorization' => "Bearer {$jwt}",
        'MCN-Protocol-Version' => '1',
    ]);

    $resp->assertStatus(200)->assertJsonPath('result.protocolVersion', $version);
})->with([
    '2025-11-25',
    '2025-06-18',
    '2025-03-26',
    '2024-11-05',
    '2024-10-07',
]);

// Added by Bug investigation
test('rejects unsupported initialize protocolVersion 2 and non-1 MCN-Protocol-Version header', function () {
    $jwt = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);
    $badParam = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => 'bad-ver-1',
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2'],
    ], [
        'Authorization' => "Bearer {$jwt}",
        'MCN-Protocol-Version' => '1',
    ]);

    $badParam->assertStatus(400)->assertJsonPath('error.data.code', 'unsupported_protocol_version');

    $jwt2 = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);
    $badFuture = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => 'bad-ver-2',
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2020-01-01'],
    ], [
        'Authorization' => "Bearer {$jwt2}",
        'MCN-Protocol-Version' => '1',
    ]);

    $badFuture->assertStatus(400)->assertJsonPath('error.data.code', 'unsupported_protocol_version');

    $jwt3 = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);
    $badHeader = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => 'bad-hdr-1',
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25'],
    ], [
        'Authorization' => "Bearer {$jwt3}",
        'MCN-Protocol-Version' => '2',
    ]);

    $badHeader->assertStatus(400)->assertJsonPath('error.data.code', 'unsupported_protocol_version');
});

// Added by Bug investigation
test('handles notifications/initialized with 202 Accepted and empty body for service token', function () {
    $jwt = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);

    $resp = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'method' => 'notifications/initialized',
    ], [
        'Authorization' => "Bearer {$jwt}",
        'MCN-Protocol-Version' => '1',
    ]);

    $resp->assertStatus(202);
    expect($resp->getContent())->toBe('');
});

test('handles tools/list and enforces idempotency replay and conflict on write tools', function () {
    $executions = 0;

    Mcn::tool('write_once')
        ->describe('Write once')
        ->param('key', 'string', 'Key')
        ->risk('write')
        ->handle(function (array $args) use (&$executions) {
            $executions++;
            return ['written' => $args['key'], 'count' => $executions];
        });

    $svcJwt = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);
    $listResp = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '1',
        'method' => 'tools/list',
    ], [
        'Authorization' => "Bearer {$svcJwt}",
        'MCN-Protocol-Version' => '1',
    ]);

    $listResp->assertStatus(200)
        ->assertJsonPath('result.tools.0.name', 'write_once')
        ->assertJsonStructure(['result' => ['tools', 'toolsetVersion']]);

    $idemKey = (string) Str::uuid();
    $u1 = $this->mintTestJwt($this->privatePem);
    $r1 = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '2',
        'method' => 'tools/call',
        'params' => [
            'name' => 'write_once',
            'arguments' => ['key' => 'abc'],
            '_meta' => ['idempotencyKey' => $idemKey],
        ],
    ], ['Authorization' => "Bearer {$u1}"]);

    $r1->assertStatus(200);
    expect($executions)->toBe(1);

    // Replay with same idempotencyKey
    $u2 = $this->mintTestJwt($this->privatePem);
    $r2 = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '3',
        'method' => 'tools/call',
        'params' => [
            'name' => 'write_once',
            'arguments' => ['key' => 'abc'],
            '_meta' => ['idempotencyKey' => $idemKey],
        ],
    ], ['Authorization' => "Bearer {$u2}"]);

    $r2->assertStatus(200)->assertJsonPath('result._meta.idempotentReplay', true);
    expect($executions)->toBe(1);

    // Simulated in-flight lock -> conflict
    $inflightKey = (string) Str::uuid();
    $lockKey = 'mcn:idem:lock:' . sha1(json_encode(['write_once', 'user-1', $inflightKey]));
    Cache::add($lockKey, 1, 30);

    $u3 = $this->mintTestJwt($this->privatePem);
    $r3 = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '4',
        'method' => 'tools/call',
        'params' => [
            'name' => 'write_once',
            'arguments' => ['key' => 'xyz'],
            '_meta' => ['idempotencyKey' => $inflightKey],
        ],
    ], ['Authorization' => "Bearer {$u3}"]);

    $r3->assertStatus(409)->assertJsonPath('error.data.code', 'conflict');
});

test('rejects oversized tool result with result_too_large', function () {
    config()->set('mcn.max_result_bytes', 2048);

    Mcn::tool('big_result')
        ->describe('Returns big payload')
        ->risk('read')
        ->handle(fn () => str_repeat('A', 5000));

    $jwt = $this->mintTestJwt($this->privatePem);
    $resp = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '5',
        'method' => 'tools/call',
        'params' => ['name' => 'big_result', 'arguments' => []],
    ], ['Authorization' => "Bearer {$jwt}"]);

    $resp->assertStatus(413)->assertJsonPath('error.data.code', 'result_too_large');
});
