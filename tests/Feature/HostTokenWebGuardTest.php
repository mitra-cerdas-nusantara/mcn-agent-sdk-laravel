<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Mcn\AgentSdk\Auth\JwkConverter;
use Workbench\App\Models\User;

beforeEach(function () {
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($key, $pem);

    config([
        'mcn.guard' => 'web',
        'mcn.host_token_key' => $pem,
        'mcn.app_public_id' => 'app_pub_123',
    ]);
});

it('returns a host token for the logged-in web user', function () {
    $resp = $this->actingAs(new GenericUser(['id' => 'web-user-1']), 'web')->getJson('/mcn/token');

    $resp->assertOk();
    expect($resp->json('token'))->toBeString();
    $claims = json_decode(JwkConverter::base64UrlDecode(explode('.', $resp->json('token'))[1]), true);
    expect($claims['sub'])->toBe('web-user-1');
});

it('returns 401 when not logged in', function () {
    $this->getJson('/mcn/token')->assertUnauthorized();
});

// actingAs() sets the user on the guard directly, so only a real cookie proves the session is read.
it('returns a host token for a session cookie login', function () {
    config([
        'session.driver' => 'file',
        'app.key' => 'base64:' . base64_encode(random_bytes(32)),
        'auth.providers.users.model' => User::class,
    ]);
    $this->artisan('migrate', ['--path' => realpath(__DIR__ . '/../../workbench/database/migrations'), '--realpath' => true]);
    $user = User::forceCreate(['id' => 'cookie-1', 'name' => 'c', 'email' => 'c@example.test', 'password' => 'x']);

    Route::middleware('web')->get('/test-login', function () use ($user) {
        Auth::login($user);

        return 'ok';
    });
    $cookie = $this->get('/test-login')->getCookie(config('session.cookie'), false);

    $this->app['auth']->forgetGuards();
    $this->app['session']->forgetDrivers();
    $this->app->forgetInstance('session.store');

    $this->call('GET', '/mcn/token', [], [$cookie->getName() => $cookie->getValue()], [], ['HTTP_ACCEPT' => 'application/json'])
        ->assertOk()
        ->assertJsonStructure(['token']);
});
