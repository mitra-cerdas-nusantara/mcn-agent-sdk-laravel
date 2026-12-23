<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Mcn\AgentSdk\Auth\BotPrincipal;
use Mcn\AgentSdk\Facades\Mcn;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;
use Mcn\AgentSdk\Tools\McnTool;

uses(MintsTestTokens::class);

beforeEach(function () {
    $keys = $this->createTestKeyPair();
    $this->privatePem = $keys['privatePem'];
    $this->logPath = sys_get_temp_dir() . '/mcn-bot-' . uniqid() . '.log';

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
    $this->mint = fn (array $header, array $claims) => $this->mintTestJwt($this->privatePem, $header, $claims);
});

afterEach(fn () => @unlink($this->logPath));

function callTool($test, string $actor, string $tool, array $meta = [])
{
    [$header, $claims] = $actor === 'bot'
        ? [['typ' => 'mcn-bot+jwt'], [
            'sub' => 'mcn:bot:b1',
            'act' => ['mcn_user' => '7', 'mcn_username' => 'sari', 'bot_name' => 'Asisten'],
        ]]
        : [[], ['sub' => $actor, 'act' => ['sub' => 'mcn:bot:b1', 'mcn_user' => '7']]];

    $claims['jti'] = (string) Str::uuid();
    $token = ($test->mint)($header, $claims);

    return $test->postJson('/mcn/mcp', [
        'jsonrpc' => '2.0',
        'id' => '1',
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => [], '_meta' => $meta],
    ], ['Authorization' => "Bearer {$token}"]);
}

function registerCounter($test, bool $allowBot, string $risk = 'write'): void
{
    $builder = Mcn::tool('counter')->describe('Counts runs')->risk($risk);

    if ($allowBot) {
        $builder->allowBot();
    }

    $builder->handle(function (array $args, $user) use ($test) {
        $test->runs++;

        return ['who' => $user->getAuthIdentifier(), 'bot' => $user instanceof BotPrincipal, 'run' => $test->runs];
    });
}

function logLines($test): array
{
    return array_map(fn ($line) => json_decode($line, true), file($test->logPath, FILE_IGNORE_NEW_LINES));
}

test('a bot cannot call a tool without allowBot, not even to replay a cached result', function () {
    registerCounter($this, allowBot: true);
    callTool($this, 'bot', 'counter', ['idempotencyKey' => 'k1'])->assertOk();

    Mcn::clear();
    registerCounter($this, allowBot: false);

    callTool($this, 'bot', 'counter', ['idempotencyKey' => 'k1'])
        ->assertStatus(403)
        ->assertJsonPath('error.data.code', 'forbidden');

    expect($this->runs)->toBe(1);
});

test('a bot reaches an allowBot handler as a BotPrincipal', function () {
    registerCounter($this, allowBot: true);

    $response = callTool($this, 'bot', 'counter')->assertOk();

    expect(json_decode($response->json('result.content.0.text'), true))
        ->toMatchArray(['who' => 'mcn:bot:b1', 'bot' => true]);
});

test('the flag does not change anything for a user', function (bool $allowBot) {
    registerCounter($this, $allowBot);

    callTool($this, 'user-1', 'counter')->assertOk();

    expect($this->runs)->toBe(1);
})->with([true, false]);

test('tools/list always carries the bot annotation, default false', function () {
    Mcn::tool('closed')->describe('Closed')->handle(fn () => 'ok');
    Mcn::tool('open')->describe('Open')->allowBot()->handle(fn () => 'ok');

    $classTool = new class extends McnTool {
        public function name(): string { return 'from_class'; }
        public function description(): string { return 'Class tool'; }
        public function allowBot(): bool { return true; }
        public function handle(array $args, mixed $user): mixed { return 'ok'; }
    };
    Mcn::getFacadeRoot()->register($classTool->toRegisteredTool());

    $token = $this->mintTestJwt($this->privatePem, ['typ' => 'mcn-bot+jwt'], ['sub' => 'mcn:bot:b1']);
    $tools = $this->postJson('/mcn/mcp', ['jsonrpc' => '2.0', 'id' => '1', 'method' => 'tools/list'], [
        'Authorization' => "Bearer {$token}",
    ])->assertOk()->json('result.tools');

    expect(collect($tools)->pluck('annotations.bot', 'name')->all())
        ->toBe(['closed' => false, 'open' => true, 'from_class' => true]);
});

test('a TypeError while a bot is acting is forbidden and the log explains the fix', function (string $source) {
    if ($source === 'gate') {
        Gate::before(fn (GenericUser $user) => true);
        Gate::define('see', fn ($user) => true);
    }

    Mcn::tool('typed')->describe('Typed')->risk('read')->allowBot()->handle(
        $source === 'gate'
            ? function (array $args, $user) {
                Gate::forUser($user)->authorize('see');

                return 'ok';
            }
            : fn (array $args, GenericUser $user) => 'ok'
    );

    callTool($this, 'bot', 'typed')->assertStatus(403)->assertJsonPath('error.data.code', 'forbidden');

    $warning = collect(logLines($this))->firstWhere('message', 'mcn.bot_type_error');
    expect($warning['context']['tool'])->toBe('typed')
        ->and($warning['context']['hint'])->toContain('BotPrincipal');
})->with(['handler', 'gate']);

test('a TypeError for a normal user stays internal', function () {
    Mcn::tool('broken')->describe('Broken')->risk('read')->handle(fn (array $args, int $user) => 'ok');

    callTool($this, 'user-1', 'broken')->assertStatus(500)->assertJsonPath('error.data.code', 'internal');
});

test('the audit log records who acted and who asked', function () {
    registerCounter($this, allowBot: true, risk: 'read');

    callTool($this, 'bot', 'counter');
    callTool($this, 'user-1', 'counter');

    [$bot, $user] = array_column(logLines($this), 'context');

    expect($bot)->toMatchArray(['actor' => 'bot', 'sub' => 'mcn:bot:b1', 'mcn_user' => '7', 'mcn_username' => 'sari'])
        ->and($user)->toMatchArray(['actor' => 'user', 'sub' => 'user-1', 'mcn_user' => '7', 'mcn_username' => null]);
});

test('two actors using the same idempotency key get their own results', function () {
    registerCounter($this, allowBot: true);

    callTool($this, 'user-1', 'counter', ['idempotencyKey' => 'same'])->assertOk();
    callTool($this, 'user-2', 'counter', ['idempotencyKey' => 'same'])->assertOk();
    callTool($this, 'bot', 'counter', ['idempotencyKey' => 'same'])->assertOk();
    $replay = callTool($this, 'bot', 'counter', ['idempotencyKey' => 'same'])->assertOk();

    expect($this->runs)->toBe(3)
        ->and($replay->json('result._meta.idempotentReplay'))->toBeTrue();
});

test('Auth::id() is null while a bot runs, even right after a user call', function () {
    Mcn::tool('whoami')->describe('Who')->risk('read')->allowBot()
        ->handle(fn () => ['id' => auth()->id()]);

    callTool($this, 'user-1', 'whoami')->assertOk();
    $response = callTool($this, 'bot', 'whoami')->assertOk();

    expect($response->json('result.content.0.text'))->toBe('{"id":null}');
});
