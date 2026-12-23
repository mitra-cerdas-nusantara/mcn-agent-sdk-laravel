<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Mcn\AgentSdk\Auth\BotPrincipal;
use Mcn\AgentSdk\Auth\UserResolver;
use Mcn\AgentSdk\Facades\Mcn;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;
use Mcn\AgentSdk\Tools\McnTool;

uses(MintsTestTokens::class);

beforeEach(function () {
    $keys = $this->createTestKeyPair();
    $this->privatePem = $keys['privatePem'];
    $this->logPath = sys_get_temp_dir() . '/mcn-guest-' . uniqid() . '.log';

    config()->set('mcn.issuer', 'https://mcn.example.test');
    config()->set('mcn.audience', 'https://tenant.example.test/mcn/mcp');
    config()->set('mcn.jwks_uri', $keys['jwksPath']);
    config()->set('mcn.cache_store', 'array');
    config()->set('mcn.user_resolver', fn (string $sub) => new GenericUser(['id' => $sub]));
    config()->set('logging.channels.mcn', [
        'driver' => 'single',
        'path' => $this->logPath,
        'level' => 'info',
        'formatter' => \Monolog\Formatter\JsonFormatter::class,
    ]);

    Mcn::clear();
    $this->runs = 0;

    $this->send = function (string $actor, string $method, array $params = []) {
        [$header, $claims] = match ($actor) {
            'guest' => [['typ' => 'mcn-guest+jwt'], ['sub' => 'mcn:guest:s1']],
            'bot' => [['typ' => 'mcn-bot+jwt'], ['sub' => 'mcn:bot:b1']],
            default => [[], ['sub' => $actor]],
        };
        $token = $this->mintTestJwt($this->privatePem, $header, $claims + ['jti' => (string) Str::uuid()]);
        $body = ['jsonrpc' => '2.0', 'id' => '1', 'method' => $method];
        if ($params !== []) {
            $body['params'] = $params;
        }

        return $this->postJson('/mcn/mcp', $body, ['Authorization' => "Bearer {$token}"]);
    };
    $this->call_ = fn (string $actor, string $tool, array $meta = []) => ($this->send)(
        $actor,
        'tools/call',
        ['name' => $tool, 'arguments' => [], '_meta' => $meta],
    );
});

afterEach(fn () => @unlink($this->logPath));

function guestResult($response): array
{
    return json_decode($response->json('result.content.0.text'), true);
}

function guestLog($test): array
{
    return array_map(fn ($line) => json_decode($line, true), file($test->logPath, FILE_IGNORE_NEW_LINES));
}

function registerProbe($test, bool $allowGuest = true, bool $allowBot = false, string $risk = 'read'): void
{
    $builder = Mcn::tool('probe')->describe('Probe')->risk($risk)->allowGuest($allowGuest)->allowBot($allowBot);

    $builder->handle(function (array $args, ?GenericUser $user = null) use ($test) {
        $test->runs++;

        return ['user' => $user?->getAuthIdentifier(), 'auth' => auth()->id()];
    });
}

test('a guest token never asks the user resolver', function () {
    config()->set('mcn.user_resolver', fn () => throw new RuntimeException('resolver must not run'));
    registerProbe($this);

    ($this->call_)('guest', 'probe')->assertOk();

    expect($this->runs)->toBe(1);
});

test('Auth is empty for a guest on the default and MCN guard, even right after a user call', function () {
    config()->set('auth.guards.mcn_test', ['driver' => 'session', 'provider' => 'users']);
    config()->set('mcn.guard', 'mcn_test');
    Mcn::tool('whoami')->describe('Who')->risk('read')->allowGuest()
        ->handle(fn () => ['default' => auth()->id(), 'mcn' => Auth::guard('mcn_test')->id()]);

    expect(guestResult(($this->call_)('user-1', 'whoami')->assertOk()))
        ->toBe(['default' => 'user-1', 'mcn' => 'user-1']);
    expect(guestResult(($this->call_)('guest', 'whoami')->assertOk()))
        ->toBe(['default' => null, 'mcn' => null]);
});

test('a guest cannot reach a closed tool, neither handler nor cached result', function () {
    registerProbe($this, allowGuest: false, risk: 'write');
    ($this->call_)('user-1', 'probe', ['idempotencyKey' => 'k1'])->assertOk();

    ($this->call_)('guest', 'probe', ['idempotencyKey' => 'k1'])
        ->assertStatus(403)
        ->assertJsonPath('error.data.code', 'forbidden');

    expect($this->runs)->toBe(1);
});

test('a public tool runs for a guest with a null user and for a signed-in user with theirs', function () {
    registerProbe($this);

    expect(guestResult(($this->call_)('guest', 'probe')->assertOk()))->toBe(['user' => null, 'auth' => null]);
    expect(guestResult(($this->call_)('user-1', 'probe')->assertOk()))->toBe(['user' => 'user-1', 'auth' => 'user-1']);
});

test('a public handler does not need a user parameter', function () {
    Mcn::tool('faculties')->describe('Faculties')->risk('read')->allowGuest()
        ->handle(fn (array $args) => ['FT']);

    ($this->call_)('guest', 'faculties')->assertOk()->assertJsonPath('result.content.0.text', '["FT"]');
});

test('a bot may call a public tool without allowBot and gets no user', function () {
    registerProbe($this);

    expect(guestResult(($this->call_)('bot', 'probe')->assertOk()))->toBe(['user' => null, 'auth' => null]);
});

test('a bot on a tool with both flags still arrives as a BotPrincipal', function () {
    Mcn::tool('both')->describe('Both')->risk('read')->allowGuest()->allowBot()
        ->handle(fn (array $args, $user) => ['bot' => $user instanceof BotPrincipal]);

    expect(guestResult(($this->call_)('bot', 'both')->assertOk()))->toBe(['bot' => true]);
});

test('allowGuest on a tool that writes is a registration error and stays closed', function (string $risk) {
    registerProbe($this, risk: $risk);

    expect(Mcn::getFacadeRoot()->validationErrors())
        ->toBe(["Tool 'probe' cannot use allowGuest(): only 'read' tools can be public"]);

    expect(($this->send)('guest', 'tools/list')->json('result.tools.0.annotations.guest'))->toBeFalse();
    ($this->call_)('guest', 'probe')->assertStatus(403)->assertJsonPath('error.data.code', 'forbidden');
    ($this->call_)('bot', 'probe')->assertStatus(403);

    expect($this->runs)->toBe(0);
})->with(['write', 'destructive']);

test('tools/list always carries the guest annotation, default false', function () {
    Mcn::tool('closed')->describe('Closed')->risk('read')->handle(fn () => 'ok');
    Mcn::tool('open')->describe('Open')->risk('read')->allowGuest()->handle(fn () => 'ok');

    $classTool = new class extends McnTool {
        public function name(): string { return 'from_class'; }
        public function description(): string { return 'Class tool'; }
        public function risk(): string { return 'read'; }
        public function allowGuest(): bool { return true; }
        public function handle(array $args, mixed $user): mixed { return 'ok'; }
    };
    Mcn::getFacadeRoot()->register($classTool->toRegisteredTool());

    $tools = ($this->send)('guest', 'tools/list')->assertOk()->json('result.tools');

    expect(collect($tools)->pluck('annotations.guest', 'name')->all())
        ->toBe(['closed' => false, 'open' => true, 'from_class' => true]);
});

test('a public handler typed User without ? is forbidden for a guest and the log explains the fix', function () {
    Mcn::tool('typed')->describe('Typed')->risk('read')->allowGuest()
        ->handle(fn (array $args, GenericUser $user) => 'ok');

    ($this->call_)('guest', 'typed')->assertStatus(403)->assertJsonPath('error.data.code', 'forbidden');

    $warning = collect(guestLog($this))->firstWhere('message', 'mcn.guest_type_error');
    expect($warning['context']['tool'])->toBe('typed')
        ->and($warning['context']['hint'])->toContain('?User')->toContain('remove the parameter');
});

test('a TypeError in a public tool stays internal for a signed-in user', function () {
    Mcn::tool('broken')->describe('Broken')->risk('read')->allowGuest()
        ->handle(fn (array $args, int $user) => 'ok');

    ($this->call_)('user-1', 'broken')->assertStatus(500)->assertJsonPath('error.data.code', 'internal');
});

test('the audit log marks guest calls', function () {
    registerProbe($this);

    ($this->call_)('guest', 'probe');

    expect(guestLog($this)[0]['context'])->toMatchArray(['actor' => 'guest', 'sub' => 'mcn:guest:s1']);
});
