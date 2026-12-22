<?php

namespace Mcn\AgentSdk\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HostTokenController
{
    public function issue(Request $request): JsonResponse
    {
        return response()->json(['error' => 'Not implemented yet'], 501);
    }
}
