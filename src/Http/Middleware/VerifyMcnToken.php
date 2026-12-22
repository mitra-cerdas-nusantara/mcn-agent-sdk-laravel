<?php

namespace Mcn\AgentSdk\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Mcn\AgentSdk\Auth\TokenVerificationException;
use Mcn\AgentSdk\Auth\TokenVerifier;
use Mcn\AgentSdk\Auth\UserResolver;
use Mcn\AgentSdk\Http\JsonRpcError;
use Symfony\Component\HttpFoundation\Response;

class VerifyMcnToken
{
    public function __construct(
        protected TokenVerifier $verifier,
        protected UserResolver $userResolver,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $rpcId = $request->input('id');
        $method = (string) $request->input('method', '');

        $authHeader = (string) $request->header('Authorization', '');
        if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches)) {
            return JsonRpcError::response($rpcId, 'unauthorized', 'Missing Bearer token');
        }

        $token = trim($matches[1]);

        try {
            $verified = $this->verifier->verify($token, $method);
        } catch (TokenVerificationException $e) {
            return JsonRpcError::response($rpcId, $e->errorCode, $e->getMessage());
        }

        if ($verified['kind'] === 'user') {
            $sub = (string) $verified['claims']['sub'];
            $user = $this->userResolver->resolve($sub, $verified['claims']);

            if ($user === null) {
                return JsonRpcError::response($rpcId, 'forbidden', 'User not found or inactive');
            }

            $guard = config('mcn.guard');
            if ($guard) {
                Auth::guard($guard)->setUser($user);
            }
            Auth::setUser($user);

            $request->attributes->set('mcn.user', $user);
        }

        $request->attributes->set('mcn.auth', $verified);

        return $next($request);
    }
}
