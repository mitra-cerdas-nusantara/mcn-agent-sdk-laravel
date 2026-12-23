<?php

use Illuminate\Contracts\Auth\Authenticatable;
use Mcn\AgentSdk\Auth\BotPrincipal;

test('builds a bot principal from the token claims', function () {
    $bot = BotPrincipal::fromClaims([
        'sub' => 'mcn:bot:bot-7',
        'act' => ['mcn_user' => '12', 'mcn_username' => 'sari', 'bot_name' => 'Asisten Kampus'],
    ]);

    expect($bot)->toBeInstanceOf(Authenticatable::class)
        ->and($bot->id())->toBe('mcn:bot:bot-7')
        ->and($bot->getAuthIdentifier())->toBe('mcn:bot:bot-7')
        ->and($bot->name())->toBe('Asisten Kampus')
        ->and($bot->isBot())->toBeTrue()
        ->and($bot->requestedBy())->toBe(['id' => '12', 'username' => 'sari']);
});

test('falls back to the id when the act claim is missing', function () {
    $bot = BotPrincipal::fromClaims(['sub' => 'mcn:bot:bot-7']);

    expect($bot->name())->toBe('mcn:bot:bot-7')
        ->and($bot->requestedBy())->toBe(['id' => null, 'username' => null]);
});
