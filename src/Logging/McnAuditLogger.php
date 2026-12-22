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
    ): void {
        $context = [
            'rid' => $rid,
            'sub' => $sub,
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
}
