<?php

namespace Mcn\AgentSdk\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class McpController
{
    public function handle(Request $request): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $request->input('id'),
            'error' => [
                'code' => -32601,
                'message' => 'Not implemented yet',
                'data' => ['code' => 'internal'],
            ],
        ], 501);
    }
}
