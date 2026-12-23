<?php

namespace Mcn\AgentSdk\Tools;

use Closure;

class ToolBuilder
{
    protected string $description = '';
    /** @var array<string, array<string, mixed>> */
    protected array $properties = [];
    /** @var array<int, string> */
    protected array $required = [];
    protected string $risk = 'write';
    protected ?bool $idempotent = null;
    protected string $version = '1.0.0';
    protected bool $allowBot = false;

    public function __construct(
        protected ToolRegistry $registry,
        protected string $name,
    ) {
    }

    public function describe(string $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function param(string $name, string $type, string $description, bool $required = true): self
    {
        $this->properties[$name] = [
            'type' => $type,
            'description' => $description,
        ];

        if ($required && !in_array($name, $this->required, true)) {
            $this->required[] = $name;
        }

        return $this;
    }

    public function risk(string $risk): self
    {
        $this->risk = $risk;
        return $this;
    }

    public function idempotent(bool $idempotent = true): self
    {
        $this->idempotent = $idempotent;
        return $this;
    }

    public function version(string $version): self
    {
        $this->version = $version;
        return $this;
    }

    /** Lets an MCN bot run this tool without a tenant user. Off by default. */
    public function allowBot(bool $allow = true): self
    {
        $this->allowBot = $allow;
        return $this;
    }

    public function handle(callable $handler): RegisteredTool
    {
        $schema = [
            'type' => 'object',
            'properties' => $this->properties === [] ? (object) [] : $this->properties,
        ];

        if ($this->required !== []) {
            $schema['required'] = $this->required;
        }

        $tool = new RegisteredTool(
            name: $this->name,
            description: $this->description,
            inputSchema: $schema,
            annotations: [
                'risk' => $this->risk,
                'idempotent' => $this->idempotent ?? ($this->risk === 'read'),
                'version' => $this->version,
                'bot' => $this->allowBot,
            ],
            handler: Closure::fromCallable($handler),
        );

        $this->registry->register($tool);

        return $tool;
    }
}
