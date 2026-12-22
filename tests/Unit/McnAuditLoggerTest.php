<?php

use Illuminate\Support\Facades\File;
use Mcn\AgentSdk\Logging\McnAuditLogger;

test('logs structured JSON per line with hashed arguments for write tools', function () {
    $logPath = sys_get_temp_dir() . '/mcn-audit-' . uniqid() . '.log';
    config()->set('logging.channels.mcn', [
        'driver' => 'single',
        'path' => $logPath,
        'level' => 'info',
        'formatter' => \Monolog\Formatter\JsonFormatter::class,
    ]);

    $logger = new McnAuditLogger();
    $logger->logToolCall(
        rid: 'req-123',
        sub: 'user-42',
        tool: 'create_order',
        risk: 'write',
        arguments: ['secret_note' => 'TOP_SECRET_PAYLOAD'],
        outcome: 'ok',
        durationMs: 12.4,
    );

    expect(File::exists($logPath))->toBeTrue();
    $line = trim((string) File::get($logPath));
    $decoded = json_decode($line, true);

    expect($decoded)->toBeArray();
    expect($decoded['context']['rid'])->toBe('req-123');
    expect($decoded['context']['sub'])->toBe('user-42');
    expect($decoded['context']['tool'])->toBe('create_order');
    expect($decoded['context']['outcome'])->toBe('ok');
    expect($decoded['context']['duration_ms'])->toBe(12);
    expect($decoded['context']['arguments_hash'])->toHaveLength(64);
    expect($line)->not->toContain('TOP_SECRET_PAYLOAD');

    @unlink($logPath);
});
