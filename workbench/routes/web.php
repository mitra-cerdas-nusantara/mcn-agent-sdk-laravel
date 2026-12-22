<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'app' => 'mcn-agent-sdk-workbench',
        'mcp' => url('/mcn/mcp'),
        'token' => url('/mcn/token'),
    ]);
});
