<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;

uses(MintsTestTokens::class);

beforeEach(function () {
    $keys = $this->createTestKeyPair();
    $this->privatePem = $keys['privatePem'];

    $jwksFile = sys_get_temp_dir() . '/mcn-test-jwks-' . uniqid() . '.json';
    file_put_contents($jwksFile, json_encode($keys['jwks']));
    $this->jwksFile = $jwksFile;

    config()->set('mcn.issuer', 'https://mcn.example.test');
    config()->set('mcn.audience', 'https://tenant.example.test/mcn/mcp');
    config()->set('mcn.jwks_uri', $jwksFile);

    Route::post('/test-mcn-verify', function () {
        return response()->json([
            'auth_id' => auth()->user()?->getAuthIdentifier(),
        ]);
    })->middleware('mcn.verify');
});

afterEach(function () {
    if (isset($this->jwksFile) && is_file($this->jwksFile)) {
        @unlink($this->jwksFile);
    }
});

test('sets authenticated user from verified sub and ignores X-AnythingLLM headers', function () {
    config()->set('mcn.user_resolver', function (string $sub) {
        if ($sub !== 'user-42') {
            return null;
        }
        return new GenericUser(['id' => 'user-42']);
    });

    $jwt = $this->mintTestJwt($this->privatePem, [], ['sub' => 'user-42']);

    $resp = $this->postJson('/test-mcn-verify', [
        'jsonrpc' => '2.0',
        'id' => '1',
        'method' => 'tools/call',
    ], [
        'Authorization' => "Bearer {$jwt}",
        'X-AnythingLLM-User-Id' => 'spoofed-admin-999',
        'X-AnythingLLM-User-Role' => 'admin',
    ]);

    $resp->assertStatus(200)->assertJson(['auth_id' => 'user-42']);
});

test('returns forbidden when resolved user is missing or inactive', function () {
    config()->set('mcn.user_resolver', fn () => null);

    $jwt = $this->mintTestJwt($this->privatePem, [], ['sub' => 'missing-user']);

    $resp = $this->postJson('/test-mcn-verify', [
        'jsonrpc' => '2.0',
        'id' => '2',
        'method' => 'tools/call',
    ], [
        'Authorization' => "Bearer {$jwt}",
    ]);

    $resp->assertStatus(403)->assertJsonPath('error.data.code', 'forbidden');

    // Inactive user
    config()->set('mcn.user_resolver', function () {
        return new GenericUser(['id' => 'inactive-1', 'is_active' => false]);
    });

    $jwt2 = $this->mintTestJwt($this->privatePem, [], ['sub' => 'inactive-1']);
    $resp2 = $this->postJson('/test-mcn-verify', [
        'jsonrpc' => '2.0',
        'id' => '3',
        'method' => 'tools/call',
    ], [
        'Authorization' => "Bearer {$jwt2}",
    ]);

    $resp2->assertStatus(403)->assertJsonPath('error.data.code', 'forbidden');
});

test('returns forbidden when service token attempts tools/call', function () {
    $jwt = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-service+jwt']);

    $resp = $this->postJson('/test-mcn-verify', [
        'jsonrpc' => '2.0',
        'id' => '4',
        'method' => 'tools/call',
    ], [
        'Authorization' => "Bearer {$jwt}",
    ]);

    $resp->assertStatus(403)->assertJsonPath('error.data.code', 'forbidden');
});

test('a bot token skips the user resolver and leaves every guard empty', function () {
    config()->set('mcn.guard', 'web');
    config()->set('mcn.user_resolver', function () {
        throw new \LogicException('The user resolver must not run for a bot');
    });

    Route::post('/test-mcn-bot', function (\Illuminate\Http\Request $request) {
        $principal = $request->attributes->get('mcn.user');

        return response()->json([
            'principal' => $principal instanceof \Mcn\AgentSdk\Auth\BotPrincipal ? $principal->id() : null,
            'auth_id' => auth()->id(),
            'guard_id' => auth()->guard('web')->id(),
        ]);
    })->middleware('mcn.verify');

    // A user left over from an earlier request in the same process (Octane, tests).
    \Illuminate\Support\Facades\Auth::guard('web')->setUser(new GenericUser(['id' => 'user-earlier']));

    $jwt = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-bot+jwt'], ['sub' => 'mcn:bot:b1']);

    $this->postJson('/test-mcn-bot', ['jsonrpc' => '2.0', 'id' => '5', 'method' => 'tools/call'], [
        'Authorization' => "Bearer {$jwt}",
    ])->assertStatus(200)->assertExactJson(['principal' => 'mcn:bot:b1', 'auth_id' => null, 'guard_id' => null]);
});
