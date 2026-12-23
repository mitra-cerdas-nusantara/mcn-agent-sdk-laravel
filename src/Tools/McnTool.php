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

    /** Return true to let an MCN bot run this tool without a tenant user. */
    public function allowBot(): bool
    {
        return false;
    }

    /**
     * Return true to open a read tool to visitors who are not signed in, so its data is public.
     * handle() gets a null user for them.
     */
    public function allowGuest(): bool
    {
        return false;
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
                'bot' => $this->allowBot(),
                'guest' => $this->allowGuest(),
            ],
            handler: fn (array $args, mixed $user) => $this->handle($args, $user),
        );
    }
}
