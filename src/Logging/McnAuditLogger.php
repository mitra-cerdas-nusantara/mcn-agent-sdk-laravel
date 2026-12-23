<?php

namespace Mcn\AgentSdk\Logging;

use Illuminate\Support\Facades\Log;

class McnAuditLogger
{
    public function logToolCall(
        string $rid,
        ?string $sub,
        string $tool,
        string $risk,
        array $arguments,
        string $outcome,
        float $durationMs,
        string $actor = 'user',
        ?string $mcnUser = null,
        ?string $mcnUsername = null,
    ): void {
        $context = [
            'rid' => $rid,
            'sub' => $sub,
            'actor' => $actor,
            'mcn_user' => $mcnUser,
            'mcn_username' => $mcnUsername,
            'tool' => $tool,
            'outcome' => $outcome,
            'duration_ms' => (int) round($durationMs),
        ];

        if (in_array($risk, ['write', 'destructive'], true)) {
            $context['arguments_hash'] = hash(
                'sha256',
                (string) json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            );
        }

        Log::channel('mcn')->info('mcn.tool_call', $context);
    }

    public function logBotTypeError(string $tool, string $error): void
    {
        Log::channel('mcn')->warning('mcn.bot_type_error', [
            'tool' => $tool,
            'error' => $error,
            'hint' => 'Accept User|Mcn\\AgentSdk\\Auth\\BotPrincipal in the handler and do not pass a bot to Gates or policies typed User.',
        ]);
    }

    public function logGuestTypeError(string $tool, string $error): void
    {
        Log::channel('mcn')->warning('mcn.guest_type_error', [
            'tool' => $tool,
            'error' => $error,
            'hint' => 'A public tool gets no user. Type the parameter ?User or remove the parameter.',
        ]);
    }
}
