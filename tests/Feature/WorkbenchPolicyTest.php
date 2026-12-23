<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Mcn\AgentSdk\Facades\Mcn;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Workbench\Database\Seeders\DatabaseSeeder;

uses(RefreshDatabase::class, WithWorkbench::class, MintsTestTokens::class);

beforeEach(function () {
    $this->app->register(\Workbench\App\Providers\WorkbenchServiceProvider::class);
    $this->seed(DatabaseSeeder::class);

    $keys = $this->createTestKeyPair();
    $this->privatePem = $keys['privatePem'];

    config()->set('mcn.issuer', 'https://mcn.example.test');
    config()->set('mcn.audience', 'http://127.0.0.1:8099/mcn/mcp');
    config()->set('mcn.jwks_uri', $keys['jwksPath']);
});

test('staff cannot view another staff submission via tools/call (forbidden), but admin can', function () {
    $audience = 'http://127.0.0.1:8099/mcn/mcp';

    // staff-1 tries to view staff-2's submission KJ-2026-002 -> forbidden
    $staffToken = $this->mintTestJwt($this->privatePem, [], [
        'aud' => $audience,
        'sub' => 'staff-1',
    ]);

    $denied = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '1',
        'method' => 'tools/call',
        'params' => [
            'name' => 'cek_status_pengajuan',
            'arguments' => ['kode' => 'KJ-2026-002'],
        ],
    ], ['Authorization' => "Bearer {$staffToken}"]);

    $denied->assertStatus(403)->assertJsonPath('error.data.code', 'forbidden');

    // staff-1 can view own submission KJ-2026-001
    $staffOwnToken = $this->mintTestJwt($this->privatePem, [], [
        'aud' => $audience,
        'sub' => 'staff-1',
    ]);

    $own = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '2',
        'method' => 'tools/call',
        'params' => [
            'name' => 'cek_status_pengajuan',
            'arguments' => ['kode' => 'KJ-2026-001'],
        ],
    ], ['Authorization' => "Bearer {$staffOwnToken}"]);

    $own->assertStatus(200);
    expect($own->json('result.content.0.text'))->toContain('approved');

    // admin-1 can view staff-2's submission KJ-2026-002
    $adminToken = $this->mintTestJwt($this->privatePem, [], [
        'aud' => $audience,
        'sub' => 'admin-1',
    ]);

    $allowed = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '3',
        'method' => 'tools/call',
        'params' => [
            'name' => 'cek_status_pengajuan',
            'arguments' => ['kode' => 'KJ-2026-002'],
        ],
    ], ['Authorization' => "Bearer {$adminToken}"]);

    $allowed->assertStatus(200);
    expect($allowed->json('result.content.0.text'))->toContain('pending');
});

test('a bot may read any submission without going through the policy', function () {
    $token = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-bot+jwt'], [
        'aud' => 'http://127.0.0.1:8099/mcn/mcp',
        'sub' => 'mcn:bot:b1',
    ]);

    $response = $this->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '4',
        'method' => 'tools/call',
        'params' => ['name' => 'cek_status_pengajuan', 'arguments' => ['kode' => 'KJ-2026-002']],
    ], ['Authorization' => "Bearer {$token}"]);

    $response->assertOk();
    expect($response->json('result.content.0.text'))->toContain('pending');
});
