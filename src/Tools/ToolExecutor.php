<?php

namespace Mcn\AgentSdk\Tools;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Mcn\AgentSdk\Auth\BotPrincipal;
use Mcn\AgentSdk\Logging\McnAuditLogger;

class ToolExecutor
{
    public function __construct(protected McnAuditLogger $logger = new McnAuditLogger())
    {
    }

    public function execute(RegisteredTool $tool, array $arguments, mixed $user): mixed
    {
        $this->validateArguments($tool->inputSchema, $arguments);

        try {
            return ($tool->handler)($arguments, $user);
        } catch (ToolExecutionException $e) {
            throw $e;
        } catch (AuthorizationException $e) {
            throw ToolExecutionException::forbidden($e->getMessage() ?: 'Forbidden');
        } catch (ModelNotFoundException) {
            throw ToolExecutionException::notFound('Resource not found');
        } catch (ValidationException $e) {
            $first = collect($e->errors())->flatten()->first();
            throw ToolExecutionException::invalidArguments(is_string($first) ? $first : 'Invalid arguments');
        } catch (\TypeError $e) {
            // Gates and handlers typed against the tenant's User model reject a bot this way.
            if ($user instanceof BotPrincipal) {
                $this->logger->logBotTypeError($tool->name, $e->getMessage());
                throw ToolExecutionException::forbidden('This tool does not accept a bot yet');
            }
            if ($user === null && $tool->allowsGuest()) {
                $this->logger->logGuestTypeError($tool->name, $e->getMessage());
                throw ToolExecutionException::forbidden('This tool does not accept a visitor yet');
            }

            throw ToolExecutionException::internal('Internal server error');
        } catch (\Throwable) {
            throw ToolExecutionException::internal('Internal server error');
        }
    }

    protected function validateArguments(array $schema, array $arguments): void
    {
        $required = $schema['required'] ?? [];
        if (is_array($required)) {
            foreach ($required as $field) {
                if (!array_key_exists($field, $arguments)) {
                    throw ToolExecutionException::invalidArguments("Missing required argument: {$field}");
                }
            }
        }

        $properties = $schema['properties'] ?? [];
        if (!is_array($properties)) {
            return;
        }

        foreach ($properties as $name => $propSchema) {
            if (!array_key_exists($name, $arguments)) {
                continue;
            }

            $value = $arguments[$name];
            $expectedType = $propSchema['type'] ?? null;
            if ($expectedType !== null && !$this->matchesType($value, $expectedType)) {
                throw ToolExecutionException::invalidArguments("Argument '{$name}' must be of type {$expectedType}");
            }
        }
    }

    protected function matchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            default => true,
        };
    }
}
