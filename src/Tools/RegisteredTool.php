<?php

namespace Mcn\AgentSdk\Tools;

use Closure;

class RegisteredTool
{
    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  array{risk: string, idempotent: bool, version: string}  $annotations
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly array $annotations,
        public readonly Closure $handler,
    ) {
    }

    public function risk(): string
    {
        return $this->annotations['risk'] ?? 'write';
    }

    public function isWriteLike(): bool
    {
        return in_array($this->risk(), ['write', 'destructive'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toMcpDefinition(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
            'annotations' => $this->annotations,
        ];
    }
}
