<?php

namespace Mcn\AgentSdk\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Mcn\AgentSdk\Auth\HostTokenSigner;

class HostTokenController
{
    public const RATE_LIMIT_PER_MINUTE = 30;

    public function __construct(protected HostTokenSigner $signer)
    {
    }

    public function issue(Request $request): JsonResponse
    {
        $guard = config('mcn.guard');
        $user = Auth::guard($guard)->user() ?? $request->user();

        if ($user === null) {
            return response()->json(['error' => 'Unauthenticated'], 401, [
                'Cache-Control' => 'no-store',
            ]);
        }

        $rateKey = 'mcn:host-token:' . $user->getAuthIdentifier();
        if (RateLimiter::tooManyAttempts($rateKey, self::RATE_LIMIT_PER_MINUTE)) {
            return response()->json(['error' => 'Too many token requests'], 429, [
                'Cache-Control' => 'no-store',
            ]);
        }
        RateLimiter::hit($rateKey, 60);

        $token = $this->signer->sign($user);

        return response()->json([
            'token' => $token,
            'expires_in' => HostTokenSigner::TTL_SECONDS,
        ], 200, [
            'Cache-Control' => 'no-store',
        ]);
    }
}
