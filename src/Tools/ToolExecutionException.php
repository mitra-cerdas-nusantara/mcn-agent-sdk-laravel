<?php

namespace Mcn\AgentSdk\Tools;

use RuntimeException;

class ToolExecutionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function invalidArguments(string $message = 'Invalid arguments'): self
    {
        return new self('invalid_arguments', $message);
    }

    public static function notFound(string $message = 'Not found'): self
    {
        return new self('not_found', $message);
    }

    public static function forbidden(string $message = 'Forbidden'): self
    {
        return new self('forbidden', $message);
    }

    public static function conflict(string $message = 'Request already in progress'): self
    {
        return new self('conflict', $message);
    }

    public static function timeout(string $message = 'Tool execution timed out'): self
    {
        return new self('timeout', $message);
    }

    public static function resultTooLarge(string $message = 'Tool result exceeds maximum allowed size'): self
    {
        return new self('result_too_large', $message);
    }

    public static function internal(string $message = 'Internal server error'): self
    {
        return new self('internal', $message);
    }
}
