<?php

namespace Mcn\AgentSdk\Tools;

use Illuminate\Contracts\Foundation\Application;

class ToolRegistry
{
    /** @var array<string, mixed> */
    protected array $tools = [];

    public function __construct(protected Application $app)
    {
    }

    public function all(): array
    {
        return $this->tools;
    }
}
