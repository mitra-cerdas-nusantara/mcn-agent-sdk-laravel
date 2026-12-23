<?php

namespace Mcn\AgentSdk\Http\Controllers;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Mcn\AgentSdk\Http\JsonRpcError;
use Mcn\AgentSdk\Logging\McnAuditLogger;
use Mcn\AgentSdk\Tools\RegisteredTool;
use Mcn\AgentSdk\Tools\ToolExecutionException;
use Mcn\AgentSdk\Tools\ToolExecutor;
use Mcn\AgentSdk\Tools\ToolRegistry;
use Symfony\Component\HttpFoundation\Response;

class McpController
{
    public const SUPPORTED_PROTOCOL_VERSION = '1';
    public const SUPPORTED_MCP_PROTOCOL_VERSIONS = [
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
        '2024-10-07',
    ];
    public const IDEMPOTENCY_TTL_SECONDS = 86400;

    public function __construct(
        protected ToolRegistry $registry,
        protected ToolExecutor $executor,
        protected McnAuditLogger $logger,
    ) {
    }

    public function handle(Request $request): Response
    {
        $rpcId = $request->input('id');
        $method = (string) $request->input('method', '');
        $params = $request->input('params', []);
        if (!is_array($params)) {
            $params = [];
        }

        $headerVersion = $request->header('MCN-Protocol-Version');
        if ($headerVersion !== null && (string) $headerVersion !== self::SUPPORTED_PROTOCOL_VERSION) {
            return JsonRpcError::response($rpcId, 'unsupported_protocol_version', 'Unsupported MCN protocol version');
        }

        return match ($method) {
            'initialize' => $this->handleInitialize($rpcId, $params),
            'notifications/initialized' => response()->noContent(202),
            'tools/list' => $this->handleToolsList($rpcId),
            'tools/call' => $this->handleToolsCall($request, $rpcId, $params),
            default => JsonRpcError::response($rpcId, 'not_found', 'Unknown JSON-RPC method'),
        };
    }

    protected function handleInitialize(mixed $rpcId, array $params): JsonResponse
    {
        $requestedVersion = $params['protocolVersion'] ?? null;
        $negotiatedVersion = self::SUPPORTED_PROTOCOL_VERSION;

        if ($requestedVersion !== null) {
            if (!is_scalar($requestedVersion) || is_bool($requestedVersion)) {
                return JsonRpcError::response($rpcId, 'unsupported_protocol_version', 'Unsupported MCN protocol version');
            }

            $version = (string) $requestedVersion;
            $supported = [self::SUPPORTED_PROTOCOL_VERSION, ...self::SUPPORTED_MCP_PROTOCOL_VERSIONS];
            if (!in_array($version, $supported, true)) {
                return JsonRpcError::response($rpcId, 'unsupported_protocol_version', 'Unsupported MCN protocol version');
            }

            $negotiatedVersion = $version;
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $rpcId,
            'result' => [
                'protocolVersion' => $negotiatedVersion,
                'capabilities' => [
                    'tools' => (object) [],
                ],
                'serverInfo' => [
                    'name' => 'mcn-agent-sdk-laravel',
                    'version' => '1.0.0',
                ],
            ],
        ]);
    }

    protected function handleToolsList(mixed $rpcId): JsonResponse
    {
        $tools = array_map(
            fn (RegisteredTool $tool) => $tool->toMcpDefinition(),
            array_values($this->registry->all())
        );

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $rpcId,
            'result' => [
                'tools' => $tools,
                'toolsetVersion' => $this->registry->toolsetVersion(),
            ],
        ]);
    }

    protected function handleToolsCall(Request $request, mixed $rpcId, array $params): JsonResponse
    {
        $start = microtime(true);
        $toolName = (string) ($params['name'] ?? '');
        $auth = $request->attributes->get('mcn.auth', []);
        $claims = is_array($auth['claims'] ?? null) ? $auth['claims'] : [];
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];

        $rid = (string) ($meta['requestId'] ?? $request->header('MCN-Request-Id') ?? $claims['rid'] ?? $rpcId ?? '');
        $sub = isset($claims['sub']) ? (string) $claims['sub'] : null;
        $kind = $auth['kind'] ?? null;
        $isBot = $kind === 'bot';
        $isGuest = $kind === 'guest';
        $act = is_array($claims['act'] ?? null) ? $claims['act'] : [];
        $log = fn (string $outcome, string $risk = 'read', array $logged = []) => $this->logger->logToolCall(
            $rid,
            $sub,
            $toolName,
            $risk,
            $logged,
            $outcome,
            (microtime(true) - $start) * 1000,
            $isBot || $isGuest ? $kind : 'user',
            isset($act['mcn_user']) ? (string) $act['mcn_user'] : null,
            isset($act['mcn_username']) ? (string) $act['mcn_username'] : null,
        );

        $tool = $this->registry->find($toolName);

        if ($tool === null) {
            $log('not_found');
            return JsonRpcError::response($rpcId, 'not_found', "Tool '{$toolName}' not found");
        }

        // Checked before the idempotency cache, so a closed tool never replays a result to a bot or a guest.
        if ($isGuest && !$tool->allowsGuest()) {
            $log('forbidden', $tool->risk());
            return JsonRpcError::response($rpcId, 'forbidden', "Tool '{$toolName}' needs a signed-in user");
        }

        if ($isBot && !$tool->allowsBot() && !$tool->allowsGuest()) {
            $log('forbidden', $tool->risk());
            return JsonRpcError::response($rpcId, 'forbidden', "Tool '{$toolName}' is not open to bots");
        }

        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) {
            $log('invalid_arguments', $tool->risk());
            return JsonRpcError::response($rpcId, 'invalid_arguments', 'Arguments must be an object');
        }

        $idempotencyKey = isset($meta['idempotencyKey']) && is_string($meta['idempotencyKey']) && $meta['idempotencyKey'] !== ''
            ? $meta['idempotencyKey']
            : null;

        // A bot on a public tool without allowBot is treated like any other visitor.
        $user = $isBot && !$tool->allowsBot() ? null : $request->attributes->get('mcn.user');
        $cache = $this->resolveCache();

        if ($tool->isWriteLike() && $idempotencyKey !== null) {
            $hash = sha1((string) json_encode([$tool->name, $sub, $idempotencyKey]));
            $resultKey = "mcn:idem:result:{$hash}";
            $lockKey = "mcn:idem:lock:{$hash}";

            $cached = $cache->get($resultKey);
            if (is_array($cached)) {
                $cached['_meta'] = array_merge($cached['_meta'] ?? [], [
                    'idempotentReplay' => true,
                ]);

                $log('replayed', $tool->risk(), $arguments);

                return response()->json([
                    'jsonrpc' => '2.0',
                    'id' => $rpcId,
                    'result' => $cached,
                ]);
            }

            $timeout = max(1, (int) config('mcn.handler_timeout', 25));
            if (!$cache->add($lockKey, 1, $timeout + 10)) {
                $log('conflict', $tool->risk(), $arguments);
                return JsonRpcError::response($rpcId, 'conflict', 'Request with this idempotencyKey is already in progress');
            }

            try {
                $result = $this->executeWithLimits($tool, $arguments, $user);
                $cache->put($resultKey, $result, self::IDEMPOTENCY_TTL_SECONDS);
                $log('ok', $tool->risk(), $arguments);

                return response()->json([
                    'jsonrpc' => '2.0',
                    'id' => $rpcId,
                    'result' => $result,
                ]);
            } catch (ToolExecutionException $e) {
                $log($e->errorCode, $tool->risk(), $arguments);
                return JsonRpcError::response($rpcId, $e->errorCode, $e->getMessage());
            } finally {
                $cache->forget($lockKey);
            }
        }

        try {
            $result = $this->executeWithLimits($tool, $arguments, $user);
            $log('ok', $tool->risk(), $arguments);

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $rpcId,
                'result' => $result,
            ]);
        } catch (ToolExecutionException $e) {
            $log($e->errorCode, $tool->risk(), $arguments);
            return JsonRpcError::response($rpcId, $e->errorCode, $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function executeWithLimits(RegisteredTool $tool, array $arguments, mixed $user): array
    {
        $timeout = max(1, (int) config('mcn.handler_timeout', 25));
        $maxBytes = max(1024, (int) config('mcn.max_result_bytes', 102400));

        $start = microtime(true);
        $usePcntl = function_exists('pcntl_async_signals') && function_exists('pcntl_signal') && function_exists('pcntl_alarm');

        if ($usePcntl) {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function () {
                throw ToolExecutionException::timeout();
            });
            pcntl_alarm($timeout);
        }

        try {
            $raw = $this->executor->execute($tool, $arguments, $user);
        } finally {
            if ($usePcntl) {
                pcntl_alarm(0);
                pcntl_signal(SIGALRM, SIG_DFL);
            }
        }

        if ((microtime(true) - $start) > $timeout) {
            throw ToolExecutionException::timeout();
        }

        $result = $this->formatResult($raw);
        $encoded = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false || strlen($encoded) > $maxBytes) {
            throw ToolExecutionException::resultTooLarge();
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatResult(mixed $raw): array
    {
        if (is_array($raw) && isset($raw['content']) && is_array($raw['content'])) {
            return $raw;
        }

        $text = is_string($raw)
            ? $raw
            : json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => (string) $text,
                ],
            ],
        ];
    }

    protected function resolveCache(): CacheRepository
    {
        $store = config('mcn.cache_store');
        return app('cache')->store($store ?: null);
    }
}
