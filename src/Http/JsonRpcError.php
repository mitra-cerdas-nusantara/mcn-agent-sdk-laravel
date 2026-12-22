<?php

namespace Mcn\AgentSdk\Http;

use Illuminate\Http\JsonResponse;

class JsonRpcError
{
    public const CODE_MAP = [
        'unauthorized' => [-32001, 401],
        'forbidden' => [-32003, 403],
        'invalid_arguments' => [-32602, 400],
        'not_found' => [-32004, 404],
        'conflict' => [-32009, 409],
        'rate_limited' => [-32029, 429],
        'result_too_large' => [-32013, 413],
        'timeout' => [-32008, 504],
        'unsupported_protocol_version' => [-32000, 400],
        'internal' => [-32603, 500],
        'unavailable' => [-32053, 503],
    ];

    public static function response(mixed $id, string $errorCode, string $message): JsonResponse
    {
        [$rpcCode, $httpStatus] = self::CODE_MAP[$errorCode] ?? [-32603, 500];

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $rpcCode,
                'message' => $message,
                'data' => [
                    'code' => $errorCode,
                ],
            ],
        ], $httpStatus);
    }
}
