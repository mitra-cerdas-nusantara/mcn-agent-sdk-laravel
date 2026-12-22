<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\File;
use Mcn\AgentSdk\Facades\Mcn;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;

uses(MintsTestTokens::class);

test('mcn:install creates tools directory and example tool', function () {
    $dir = sys_get_temp_dir() . '/mcn-install-' . uniqid();
    config()->set('mcn.tools_path', $dir);

    $this->artisan('mcn:install')
        ->assertExitCode(0);

    expect(File::exists($dir . '/ExampleStatusTool.php'))->toBeTrue();

    File::deleteDirectory($dir);
});

test('mcn:keys generates ES256 keypair and refuses overwrite without --force', function () {
    $keyPath = sys_get_temp_dir() . '/mcn-key-' . uniqid() . '.pem';

    $this->artisan('mcn:keys', ['--path' => $keyPath])
        ->expectsOutputToContain('BEGIN PUBLIC KEY')
        ->assertExitCode(0);

    expect(File::exists($keyPath))->toBeTrue();
    expect(openssl_pkey_get_private(File::get($keyPath)))->not->toBeFalse();

    $this->artisan('mcn:keys', ['--path' => $keyPath])
        ->expectsOutputToContain('Use --force to overwrite')
        ->assertExitCode(1);

    $this->artisan('mcn:keys', ['--path' => $keyPath, '--force' => true])
        ->assertExitCode(0);

    @unlink($keyPath);
});

test('mcn:tools lists tools and runs tool as specified user through production executor', function () {
    Mcn::clear();
    Mcn::tool('secret_action')
        ->describe('Secret action')
        ->risk('read')
        ->handle(function (array $args, $user) {
            if ($user?->getAuthIdentifier() !== 'admin-1') {
                throw new AuthorizationException('Admins only');
            }
            return ['ok' => true, 'user' => $user->getAuthIdentifier()];
        });

    config()->set('mcn.user_resolver', fn (string $sub) => new GenericUser(['id' => $sub]));

    $this->artisan('mcn:tools')
        ->expectsOutputToContain('secret_action')
        ->assertExitCode(0);

    $this->artisan('mcn:tools', ['--run' => 'secret_action', '--as' => 'staff-1'])
        ->expectsOutputToContain('[forbidden]')
        ->assertExitCode(1);

    $this->artisan('mcn:tools', ['--run' => 'secret_action', '--as' => 'admin-1'])
        ->expectsOutputToContain('"ok": true')
        ->assertExitCode(0);
});

test('mcn:doctor validates config, jwks, host key, and tools', function () {
    Mcn::clear();
    $keys = $this->createTestKeyPair();

    config()->set('mcn.issuer', 'https://mcn.example.test');
    config()->set('mcn.audience', 'https://tenant.example.test/mcn/mcp');
    config()->set('mcn.app_public_id', 'app_123');
    config()->set('mcn.jwks_uri', $keys['jwksPath']);
    config()->set('mcn.host_token_key', $keys['privatePem']);

    $this->artisan('mcn:doctor')
        ->expectsOutputToContain('[OK] Host token private key is valid.')
        ->assertExitCode(0);
});
