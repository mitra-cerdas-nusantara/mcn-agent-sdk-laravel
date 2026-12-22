<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Mcn\AgentSdk\Facades\Mcn;
use Mcn\AgentSdk\Tools\ToolExecutionException;
use Mcn\AgentSdk\Tools\ToolExecutor;

beforeEach(function () {
    Mcn::clear();
});

test('registers tool via fluent API with default risk write and stable toolsetVersion', function () {
    Mcn::tool('create_ticket')
        ->describe('Create a support ticket')
        ->param('title', 'string', 'Ticket title')
        ->handle(fn (array $args) => ['id' => 1, 'title' => $args['title']]);

    $tool = Mcn::find('create_ticket');
    expect($tool)->not->toBeNull();
    expect($tool->risk())->toBe('write');
    expect($tool->annotations['idempotent'])->toBeFalse();
    expect(Mcn::validationErrors())->toBe([]);

    $v1 = Mcn::toolsetVersion();
    expect($v1)->toHaveLength(64);

    // Re-registering in different order yields identical toolsetVersion
    Mcn::clear();
    Mcn::tool('alpha_tool')->describe('Alpha')->risk('read')->handle(fn () => 'a');
    Mcn::tool('create_ticket')->describe('Create a support ticket')->param('title', 'string', 'Ticket title')->handle(fn () => 'b');
    $orderA = Mcn::toolsetVersion();

    Mcn::clear();
    Mcn::tool('create_ticket')->describe('Create a support ticket')->param('title', 'string', 'Ticket title')->handle(fn () => 'b');
    Mcn::tool('alpha_tool')->describe('Alpha')->risk('read')->handle(fn () => 'a');
    $orderB = Mcn::toolsetVersion();

    expect($orderA)->toBe($orderB);
});

test('collects validation errors for invalid tool names, empty descriptions, and missing param descriptions', function () {
    Mcn::tool('InvalidCamelCase')
        ->describe('')
        ->param('x', 'string', '')
        ->handle(fn () => null);

    $errors = Mcn::validationErrors();
    expect($errors)->toHaveCount(3);
});

test('auto-discovers McnTool classes from configured directory', function () {
    $dir = sys_get_temp_dir() . '/mcn-tools-' . uniqid();
    mkdir($dir, 0777, true);

    $classFile = $dir . '/PingTool.php';
    file_put_contents($classFile, <<<'PHP'
<?php
namespace Tests\TempTools;

use Mcn\AgentSdk\Tools\McnTool;

class PingTool extends McnTool
{
    public function name(): string { return 'ping_pong'; }
    public function description(): string { return 'Responds with pong'; }
    public function risk(): string { return 'read'; }
    public function handle(array $args, mixed $user): mixed { return ['pong' => true]; }
}
PHP);

    config()->set('mcn.tools_path', $dir);
    Mcn::clear();

    $tool = Mcn::find('ping_pong');
    expect($tool)->not->toBeNull();
    expect($tool->risk())->toBe('read');

    @unlink($classFile);
    @rmdir($dir);
});

test('executor validates arguments and maps exceptions safely', function () {
    $executor = new ToolExecutor();

    $tool = Mcn::tool('check_item')
        ->describe('Check item')
        ->param('count', 'integer', 'Item count')
        ->risk('read')
        ->handle(function (array $args) {
            return match ($args['count']) {
                1 => throw new AuthorizationException('No access'),
                2 => throw new ModelNotFoundException('Secret SQL table missing'),
                3 => throw new ValidationException(Validator::make([], ['count' => 'required'])),
                4 => throw new \RuntimeException('DB password leaked at /var/www/app.php:99'),
                default => ['ok' => true],
            };
        });

    // Missing required
    expect(fn () => $executor->execute($tool, [], null))
        ->toThrow(ToolExecutionException::class, 'Missing required argument: count');

    // Wrong type
    try {
        $executor->execute($tool, ['count' => 'not-an-int'], null);
        $this->fail('Expected invalid_arguments');
    } catch (ToolExecutionException $e) {
        expect($e->errorCode)->toBe('invalid_arguments');
    }

    // AuthorizationException -> forbidden
    try {
        $executor->execute($tool, ['count' => 1], null);
    } catch (ToolExecutionException $e) {
        expect($e->errorCode)->toBe('forbidden');
    }

    // ModelNotFoundException -> not_found
    try {
        $executor->execute($tool, ['count' => 2], null);
    } catch (ToolExecutionException $e) {
        expect($e->errorCode)->toBe('not_found');
        expect($e->getMessage())->not->toContain('Secret SQL');
    }

    // ValidationException -> invalid_arguments
    try {
        $executor->execute($tool, ['count' => 3], null);
    } catch (ToolExecutionException $e) {
        expect($e->errorCode)->toBe('invalid_arguments');
    }

    // Unexpected Throwable -> internal without sensitive details
    try {
        $executor->execute($tool, ['count' => 4], null);
    } catch (ToolExecutionException $e) {
        expect($e->errorCode)->toBe('internal');
        expect($e->getMessage())->toBe('Internal server error');
    }
});
