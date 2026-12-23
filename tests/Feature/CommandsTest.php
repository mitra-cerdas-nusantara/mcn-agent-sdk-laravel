<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Artisan;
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
        ->expectsOutputToContain('MCN_PRIVATE_KEY=')
        ->expectsOutputToContain('MCN_KEY_ID=<key ID returned by MCN>')
        ->expectsOutputToContain('Optional')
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

    Artisan::call('mcn:tools');
    expect(Artisan::output())->toMatch('/\|\s*Bot\s*\|/')->toMatch('/secret_action.*\|\s*no\s*\|/');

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
        ->expectsOutputToContain('[OK] Config MCN_URL=https://mcn.example.test, MCN_ENDPOINT_URL=https://tenant.example.test/mcn/mcp')
        ->expectsOutputToContain('[OK] Host token private key is valid.')
        ->assertExitCode(0);
});

test('mcn:doctor warns with new env names when config is missing', function () {
    Mcn::clear();

    config()->set('mcn.issuer', '');
    config()->set('mcn.audience', '');
    config()->set('mcn.app_public_id', '');
    config()->set('mcn.host_token_key', '');
    config()->set('mcn.jwks_uri', '');

    $this->artisan('mcn:doctor')
        ->expectsOutputToContain('[FAIL] MCN_URL (mcn.issuer) must be configured.')
        ->expectsOutputToContain('[FAIL] MCN_ENDPOINT_URL (mcn.audience) is empty. Set APP_URL or MCN_ENDPOINT_URL.')
        ->expectsOutputToContain('[WARN] MCN_APP_ID (mcn.app_public_id) is empty (required for /mcn/token).')
        ->expectsOutputToContain('[WARN] MCN_APP_SECRET is not configured. Create one in MCN: Pengaturan App -> Login user.')
        ->assertExitCode(1);
});

function configureDoctor(array $keys, ?string $appSecret): void
{
    Mcn::clear();
    config()->set('mcn.issuer', 'https://mcn.example.test');
    config()->set('mcn.audience', 'https://tenant.example.test/mcn/mcp');
    config()->set('mcn.app_public_id', 'app_123');
    config()->set('mcn.jwks_uri', $keys['jwksPath']);
    config()->set('mcn.host_token_key', null);
    config()->set('mcn.app_secret', $appSecret);
}

test('mcn:doctor accepts a well-formed MCN_APP_SECRET and never prints it', function () {
    configureDoctor($this->createTestKeyPair(), 'k_abc.Sup3rS3cret');

    expect(Artisan::call('mcn:doctor'))->toBe(0);
    expect(Artisan::output())
        ->toContain('[OK] MCN_APP_SECRET is well formed.')
        ->not->toContain('Sup3rS3cret')
        ->not->toContain('[WARN] MCN_APP_SECRET');
});

test('mcn:doctor fails on a malformed MCN_APP_SECRET and never prints it', function () {
    configureDoctor($this->createTestKeyPair(), 'Sup3rS3cret');

    expect(Artisan::call('mcn:doctor'))->toBe(1);
    expect(Artisan::output())
        ->toContain('[FAIL] MCN_APP_SECRET must be <key ID>.<secret>')
        ->not->toContain('Sup3rS3cret');
});

test('mcn:tools shows which tools are public', function () {
    Mcn::clear();
    Mcn::tool('faculties')->describe('Faculties')->risk('read')->allowGuest()->handle(fn () => []);

    $this->artisan('mcn:tools')
        ->expectsTable(['Name', 'Risk', 'Bot', 'Guest', 'Version', 'Description'], [
            ['faculties', 'read', 'no', 'yes', '1.0.0', 'Faculties'],
        ])
        ->assertExitCode(0);
});
