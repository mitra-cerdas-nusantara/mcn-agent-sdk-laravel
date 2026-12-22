<?php

namespace Mcn\AgentSdk\Auth;

use RuntimeException;

class TokenVerificationException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function unauthorized(string $message = 'Unauthorized'): self
    {
        return new self('unauthorized', $message);
    }

    public static function forbidden(string $message = 'Forbidden'): self
    {
        return new self('forbidden', $message);
    }
}
