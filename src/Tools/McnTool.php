<?php

namespace Mcn\AgentSdk\Tools;

abstract class McnTool
{
    abstract public function name(): string;

    abstract public function description(): string;

    /**
     * @return array<string, array{type: string, description: string, required?: bool}>
     */
    public function params(): array
    {
        return [];
    }

    public function risk(): string
    {
        return 'write';
    }

    public function idempotent(): bool
    {
        return $this->risk() === 'read';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    abstract public function handle(array $args, mixed $user): mixed;

    public function toRegisteredTool(): RegisteredTool
    {
        $properties = [];
        $required = [];

        foreach ($this->params() as $paramName => $spec) {
            $properties[$paramName] = [
                'type' => $spec['type'] ?? 'string',
                'description' => $spec['description'] ?? '',
            ];
            if ($spec['required'] ?? true) {
                $required[] = $paramName;
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? (object) [] : $properties,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return new RegisteredTool(
            name: $this->name(),
            description: $this->description(),
            inputSchema: $schema,
            annotations: [
                'risk' => $this->risk(),
                'idempotent' => $this->idempotent(),
                'version' => $this->version(),
            ],
            handler: fn (array $args, mixed $user) => $this->handle($args, $user),
        );
    }
}
